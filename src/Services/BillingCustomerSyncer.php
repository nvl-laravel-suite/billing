<?php

declare(strict_types=1);

namespace Nvl\Billing\Services;

use Carbon\CarbonImmutable;

/**
 * Persists signed provider customer changes through atomic local write boundaries.
 *
 * @internal
 */
final readonly class BillingCustomerSyncer
{
    /** Reuse the same subscription writer and committed fact publisher. */
    public function __construct(private BillingSubscriptionSyncer $subscriptions, private BillingEvents $events) {}

    /**
     * Apply a customer update unless a newer provider event was already applied.
     *
     * @param  array<string, mixed>  $customer
     * @param  int|null  $eventCreatedAt  The signed event's provider `created` Unix time
     */
    public function updateCustomer(array $customer, ?int $eventCreatedAt = null): void
    {
        $id = $customer['id'] ?? null;
        if (! is_string($id)) {
            return;
        }

        $account = BillingModelRegistry::accountQuery()->where('stripe_id', $id)->first();
        if ($account === null || $account->provider_deleted_at !== null) {
            return;
        }

        $changes = [];
        if (array_key_exists('name', $customer)) {
            if (is_string($customer['name'])) {
                $trimmedName = trim($customer['name']);
                $changes['name'] = $trimmedName === '' ? null : $trimmedName;
            } elseif ($customer['name'] === null) {
                $changes['name'] = null;
            }
        }
        if (is_string($customer['email'] ?? null) && filter_var($customer['email'], FILTER_VALIDATE_EMAIL) !== false) {
            $changes['email'] = $customer['email'];
        }
        if ($changes !== []) {
            $account->getConnection()->transaction(function () use ($account, $changes, $eventCreatedAt): void {
                $account->setRawAttributes($account->newQuery()->whereKey($account->getKey())->lockForUpdate()->firstOrFail()->getAttributes(), true);
                if ($account->provider_deleted_at !== null) {
                    return;
                }
                $appliedAt = $account->provider_customer_updated_at?->getTimestamp();
                if ($appliedAt !== null && ($eventCreatedAt === null || $eventCreatedAt < $appliedAt)) {
                    return;
                }
                $account->forceFill($changes);
                $contactChanged = $account->isDirty(array_keys($changes));
                if ($eventCreatedAt !== null) {
                    $account->provider_customer_updated_at = CarbonImmutable::createFromTimestamp($eventCreatedAt, date_default_timezone_get());
                }
                if ($account->isDirty()) {
                    $account->save();
                }
                if ($contactChanged) {
                    $this->events->accountChanged($account, 'customer_updated');
                }
            });
        }
    }

    /** @param array<string, mixed> $customer */
    public function deleteCustomer(array $customer): void
    {
        $id = $customer['id'] ?? null;
        if (! is_string($id)) {
            return;
        }

        $account = BillingModelRegistry::accountQuery()->where('stripe_id', $id)->first();
        if ($account === null || $account->provider_deleted_at !== null) {
            return;
        }

        $account->getConnection()->transaction(function () use ($account): void {
            $account->setRawAttributes($account->newQuery()->whereKey($account->getKey())->lockForUpdate()->firstOrFail()->getAttributes(), true);
            if ($account->stripe_id === null || $account->provider_deleted_at !== null) {
                return;
            }
            $hadTrialSubscription = false;
            foreach (BillingModelRegistry::subscriptionQuery()->where('billing_account_id', $account->id)->get() as $subscription) {
                if ($subscription->stripe_status === 'trialing' || $subscription->getAttribute('trial_ends_at') !== null) {
                    $hadTrialSubscription = true;
                }
                $this->subscriptions->cancel($subscription, $account);
            }
            $native = $account->getRawOriginal('owner_scope_key') !== null;
            $consumeTrial = $account->trial_consumed_at === null
                && ($hadTrialSubscription || ($account->pending_checkout_trial_days ?? 0) > 0);
            $attributes = [
                ...($native ? ['provider_deleted_at' => now()] : ['stripe_id' => null]),
                'pm_type' => null,
                'pm_last_four' => null,
                'pending_checkout_attempt_id' => null,
                'pending_checkout_price' => null,
                'pending_checkout_request_hash' => null,
                'pending_checkout_session_id' => null,
                'pending_checkout_url' => null,
                'pending_checkout_expires_at' => null,
                'pending_checkout_trial_days' => null,
            ];
            if ($consumeTrial) {
                $attributes['trial_consumed_at'] = now();
            }
            $account->forceFill($attributes)->save();
            if ($consumeTrial) {
                $this->events->accountChanged($account, 'trial_consumed');
            }
            $this->events->accountChanged($account, 'customer_deleted');
        });
    }
}
