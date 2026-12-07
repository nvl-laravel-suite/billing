<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Nvl\Billing\Definitions\Tables\BillingTables;
use Nvl\Billing\Ownership\BillingCustomerIdentityConstraint;
use Nvl\Support\Config\PackageStorage;
use Nvl\Support\Ownership\Services\OwnershipConstraintInspector;

/** Replaces the unconditional Stripe customer freeze trigger so deleted customers can subscribe again. */
return new class extends Migration
{
    /** Use the same actual connection as the Billing models and earlier migrations. */
    public function getConnection(): ?string
    {
        return PackageStorage::connection('billing');
    }

    /** Upgrade already-adopted Billing account tables to permit replacement only after provider deletion. */
    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());
        $table = BillingTables::get(BillingTables::Accounts);
        if (! $schema->hasTable($table) || ! $schema->hasColumn($table, 'provider_deleted_at') || ! $schema->hasColumn($table, 'owner_scope_key')) {
            return;
        }

        (new BillingCustomerIdentityConstraint(new OwnershipConstraintInspector))
            ->upgradeIfLegacyInstalled($schema->getConnection(), $table);
    }

    /** Restore the previous unconditional trigger on adopted databases when rolling back. */
    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());
        $table = BillingTables::get(BillingTables::Accounts);
        if (! $schema->hasTable($table) || ! $schema->hasColumn($table, 'provider_deleted_at') || ! $schema->hasColumn($table, 'owner_scope_key')) {
            return;
        }

        (new BillingCustomerIdentityConstraint(new OwnershipConstraintInspector))
            ->downgradeToLegacyIfInstalled($schema->getConnection(), $table);
    }
};
