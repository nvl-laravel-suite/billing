<?php

declare(strict_types=1);

namespace Nvl\Billing\Services;

use DomainException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Nvl\Billing\Contracts\BillingGateway;
use Nvl\Billing\Contracts\BillingManagementAccess;
use Nvl\Billing\Enums\BillingResponseCode;
use Nvl\Billing\Exceptions\BillingException;
use Nvl\Billing\Models\BillingAccount;
use Nvl\Support\Auth\CanonicalActorResolver;

/**
 * Updates the owner-owned contact used for Stripe billing correspondence.
 *
 * @api
 */
final readonly class BillingContacts
{
    /** Maximum provider synchronization attempts allowed under concurrent contact updates. */
    private const int MAX_RETRIES = 3;

    /** Inject actor, authorization, and Stripe boundaries. */
    public function __construct(
        private CanonicalActorResolver $actors,
        private BillingManagementAccess $management,
        private BillingGateway $gateway,
        private ?BillingEvents $events = null,
    ) {}

    /** Change the contact only after the host authorizes this owner. */
    public function update(string $owner, Authenticatable $actor, string $name, string $email): BillingAccount
    {
        if (config('nvl-billing.enabled') !== true) {
            throw BillingException::because(BillingResponseCode::FeatureDisabled, 'Billing is disabled.');
        }
        if (! Str::isUuid($owner)) {
            throw new InvalidArgumentException('A valid UUID billing owner identifier is required.');
        }

        $actor = $this->actors->resolve($actor);
        $this->management->assertCanManage($actor, $owner);

        $name = trim($name);
        $email = trim($email);
        if ($name === '' || strlen($name) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 255) {
            throw new InvalidArgumentException('A valid billing contact name and email are required.');
        }

        $connection = BillingModelRegistry::newAccount()->getConnection();
        $account = BillingModelRegistry::accountQuery()->where('tenant_id', $owner)->first();
        if ($account === null) {
            try {
                return $connection->transaction(function () use ($owner, $name, $email): BillingAccount {
                    $created = BillingModelRegistry::accountQuery()->create(['tenant_id' => $owner, 'name' => $name, 'email' => $email]);
                    ($this->events ?? BillingEvents::current())->accountChanged($created, 'created');

                    return $created;
                });
            } catch (UniqueConstraintViolationException) {
                $account = BillingModelRegistry::accountQuery()->where('tenant_id', $owner)->firstOrFail();
            }
        }

        $synchronized = null;
        for ($attempt = 0; $attempt < self::MAX_RETRIES; $attempt++) {
            if ($account->stripe_id !== null && $account->provider_deleted_at === null && $this->contact($account) !== $synchronized) {
                if ($account->getConnection()->transactionLevel() !== 0) {
                    throw new DomainException('Remote billing contact updates must start outside a database transaction.');
                }
                $synchronized = $this->contact($account);
                $this->gateway->updateCustomer($account, $name, $email);
            }

            $persisted = $account->getConnection()->transaction(function () use ($account, $name, $email, $synchronized): bool {
                $locked = $account->newQuery()->whereKey($account->getKey())->lockForUpdate()->firstOrFail();
                $account->setRawAttributes($locked->getAttributes(), true);
                if ($account->stripe_id !== null && $account->provider_deleted_at === null && $this->contact($account) !== $synchronized) {
                    return false;
                }
                $account->forceFill(['name' => $name, 'email' => $email]);
                $changed = $account->isDirty(['name', 'email']);
                $account->save();
                if ($changed) {
                    ($this->events ?? BillingEvents::current())->accountChanged($account, 'contact_updated');
                }

                return true;
            });

            if ($persisted) {
                return $account;
            }
        }

        throw BillingException::because(BillingResponseCode::ReconciliationRequired, 'Billing contact changed concurrently during provider synchronization; retry with current state.');
    }

    /**
     * Capture the provider identity and contact a remote update was based on.
     *
     * @return array{stripe_id:mixed,provider_deleted_at:int|null,name:mixed,email:mixed}
     */
    private function contact(BillingAccount $account): array
    {
        return [
            'stripe_id' => $account->stripe_id,
            'provider_deleted_at' => $account->provider_deleted_at?->getTimestamp(),
            'name' => $account->name,
            'email' => $account->email,
        ];
    }
}
