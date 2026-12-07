<?php

declare(strict_types=1);

namespace Nvl\Billing\Ownership;

use Illuminate\Database\Connection;
use Nvl\Support\Ownership\Exceptions\OwnershipConfigurationInvalid;
use Nvl\Support\Ownership\Exceptions\OwnershipSchemaNotReady;
use Nvl\Support\Ownership\Services\OwnershipConstraintInspector;

/**
 * Freezes an active Stripe customer identity while permitting replacement after provider deletion.
 *
 * @internal
 */
final readonly class BillingCustomerIdentityConstraint
{
    private const string MESSAGE = 'NVL ownership partition is invalid or immutable';

    /** Inspect canonical protocol trigger names for the accounts table. */
    public function __construct(private OwnershipConstraintInspector $inspector) {}

    /** Install the active customer-identity trigger and retire the older unconditional freeze trigger. */
    public function install(Connection $connection, string $table): void
    {
        $this->dropTrigger($connection, $table, self::legacyPurpose());
        $grammar = $connection->getQueryGrammar();
        $oldStripe = 'OLD.'.$grammar->wrap('stripe_id');
        $newStripe = 'NEW.'.$grammar->wrap('stripe_id');
        $oldDeleted = 'OLD.'.$grammar->wrap('provider_deleted_at');
        $newDeleted = 'NEW.'.$grammar->wrap('provider_deleted_at');
        $changed = $this->changed($connection, $oldStripe, $newStripe);
        $condition = "({$oldStripe} IS NOT NULL AND ({$changed}) AND NOT ({$oldDeleted} IS NOT NULL AND {$newDeleted} IS NULL AND {$newStripe} IS NOT NULL))"
            ." OR ({$oldDeleted} IS NOT NULL AND {$newDeleted} IS NULL AND ({$newStripe} IS NULL OR NOT ({$changed})))";

        $this->createTrigger($connection, $table, self::activePurpose(), $condition);
    }

    /** Require the active customer-identity trigger and reject a retired unconditional trigger. */
    public function assertPresent(Connection $connection, string $table): void
    {
        $this->inspector->assertPresent($connection, $table, 'update', self::activePurpose());
        if ($this->hasTrigger($connection, $table, self::legacyPurpose())) {
            throw new OwnershipSchemaNotReady('A retired billing customer identity constraint must be replaced before financial effects.');
        }
    }

    /** Replace the legacy unconditional trigger on already-adopted storage without touching unadopted tables. */
    public function upgradeIfLegacyInstalled(Connection $connection, string $table): void
    {
        if ($this->hasTrigger($connection, $table, self::legacyPurpose())) {
            $this->install($connection, $table);
        }
    }

    /** Restore the legacy unconditional trigger when rolling back an adopted database. */
    public function downgradeToLegacyIfInstalled(Connection $connection, string $table): void
    {
        if (! $this->hasTrigger($connection, $table, self::activePurpose())) {
            return;
        }

        $this->dropTrigger($connection, $table, self::activePurpose());
        $grammar = $connection->getQueryGrammar();
        $oldStripe = 'OLD.'.$grammar->wrap('stripe_id');
        $newStripe = 'NEW.'.$grammar->wrap('stripe_id');
        $condition = "({$oldStripe} IS NOT NULL AND ({$this->changed($connection, $oldStripe, $newStripe)}))";

        $this->createTrigger($connection, $table, self::legacyPurpose(), $condition);
    }

    /** Return whether a protocol trigger for the given purpose is installed on the physical table. */
    public function hasTrigger(Connection $connection, string $table, string $purpose): bool
    {
        $name = $this->inspector->name($connection, $table, 'update', $purpose);
        [$namespace, $logicalTable] = $connection->getSchemaBuilder()->parseSchemaAndTable($table, true);
        $physicalName = $connection->getTablePrefix().$logicalTable;
        $catalog = $connection->getQueryGrammar()->wrap($namespace ?? 'main').'.sqlite_master';

        return match ($connection->getDriverName()) {
            'sqlite' => $connection->selectOne("SELECT name FROM {$catalog} WHERE type = 'trigger' AND tbl_name = ? AND name = ?", [$physicalName, $name], false) !== null,
            'pgsql' => $connection->selectOne('SELECT tgname FROM pg_trigger WHERE tgname = ? AND tgrelid = to_regclass(?) AND NOT tgisinternal', [$name, $connection->getQueryGrammar()->wrapTable($table)], false) !== null,
            default => false,
        };
    }

    /** Stable purpose identifier for the current replaceable-after-deletion trigger. */
    public static function activePurpose(): string
    {
        return 'assigned-until-deleted:'.hash('sha256', json_encode(['stripe_id', 'provider_deleted_at'], JSON_THROW_ON_ERROR));
    }

    /** Stable purpose identifier for the retired unconditional freezeAssigned trigger. */
    public static function legacyPurpose(): string
    {
        return 'assigned:'.hash('sha256', json_encode(['stripe_id'], JSON_THROW_ON_ERROR));
    }

    /** Install or replace one BEFORE UPDATE trigger on SQLite or PostgreSQL. */
    private function createTrigger(Connection $connection, string $table, string $purpose, string $condition): void
    {
        $grammar = $connection->getQueryGrammar();
        $triggerName = $this->inspector->name($connection, $table, 'update', $purpose);
        $name = $grammar->wrap($triggerName);
        $target = $grammar->wrapTable($table);
        $message = self::MESSAGE;

        if ($connection->getDriverName() === 'sqlite') {
            $connection->statement("DROP TRIGGER IF EXISTS {$name}");
            $connection->statement("CREATE TRIGGER {$name} BEFORE UPDATE ON {$target} FOR EACH ROW WHEN {$condition} BEGIN SELECT RAISE(ABORT, '{$message}'); END");

            return;
        }
        if ($connection->getDriverName() === 'pgsql') {
            $function = $grammar->wrap($triggerName.'_fn');
            $connection->statement('CREATE OR REPLACE FUNCTION '.$function.'() RETURNS trigger LANGUAGE plpgsql AS $nvl$ BEGIN IF '.$condition." THEN RAISE EXCEPTION '{$message}'; END IF; RETURN NEW; END; ".'$nvl$');
            $connection->statement("DROP TRIGGER IF EXISTS {$name} ON {$target}");
            $connection->statement("CREATE TRIGGER {$name} BEFORE UPDATE ON {$target} FOR EACH ROW EXECUTE FUNCTION {$function}()");

            return;
        }

        throw new OwnershipConfigurationInvalid('Unsupported ownership constraint driver.');
    }

    /** Drop one protocol trigger (and its PostgreSQL trigger function) if present. */
    private function dropTrigger(Connection $connection, string $table, string $purpose): void
    {
        $grammar = $connection->getQueryGrammar();
        $triggerName = $this->inspector->name($connection, $table, 'update', $purpose);
        $name = $grammar->wrap($triggerName);
        $target = $grammar->wrapTable($table);

        if ($connection->getDriverName() === 'sqlite') {
            $connection->statement("DROP TRIGGER IF EXISTS {$name}");

            return;
        }
        if ($connection->getDriverName() === 'pgsql') {
            $function = $grammar->wrap($triggerName.'_fn');
            $connection->statement("DROP TRIGGER IF EXISTS {$name} ON {$target}");
            $connection->statement("DROP FUNCTION IF EXISTS {$function}()");

            return;
        }

        throw new OwnershipConfigurationInvalid('Unsupported ownership constraint driver.');
    }

    /** Compare stored values exactly across collations and NULLs. */
    private function changed(Connection $connection, string $old, string $new): string
    {
        return match ($connection->getDriverName()) {
            'pgsql' => 'to_jsonb('.$old.') IS DISTINCT FROM to_jsonb('.$new.')',
            'sqlite' => $old.' COLLATE BINARY IS NOT '.$new.' COLLATE BINARY',
            default => throw new OwnershipConfigurationInvalid('Unsupported ownership constraint driver.'),
        };
    }
}
