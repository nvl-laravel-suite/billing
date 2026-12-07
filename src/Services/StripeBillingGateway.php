<?php

declare(strict_types=1);

namespace Nvl\Billing\Services;

use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Laravel\Cashier\Cashier;
use Nvl\Billing\Contracts\BillingGateway;
use Nvl\Billing\Enums\BillingResponseCode;
use Nvl\Billing\Exceptions\BillingException;
use Nvl\Billing\Models\BillingAccount;

/**
 * Calls Stripe for hosted sessions while Cashier owns local subscription sync.
 *
 * @phpstan-import-type CheckoutSession from BillingGateway
 *
 * @internal
 */
final class StripeBillingGateway implements BillingGateway
{
    /** Create one hosted Checkout with idempotent customer and session requests.
     * @return CheckoutSession
     */
    public function checkout(
        BillingAccount $account,
        string $price,
        int $trialDays,
        string $successUrl,
        string $cancelUrl,
        CarbonImmutable $expiresAt,
        string $attemptId,
    ): array {
        if ($account->provider_deleted_at !== null) {
            $this->replaceDeletedCustomer($account, $attemptId);
        } elseif ($account->stripe_id === null) {
            $account->createAsStripeCustomer([], ['idempotency_key' => "{$attemptId}-customer"]);
        }

        $customerId = $account->stripe_id;
        if ($customerId === null) {
            throw BillingException::because(BillingResponseCode::ProviderPayloadInvalid, 'Stripe did not return a billing customer.');
        }

        $subscriptionType = config('nvl-billing.subscription_type', 'default');
        if (! is_string($subscriptionType) || $subscriptionType === '') {
            throw BillingException::because(BillingResponseCode::InvalidConfiguration, 'billing.subscription_type must be a nonempty string.');
        }

        $subscriptionData = [
            'metadata' => [
                'type' => $subscriptionType,
                ...($account->tenant_id !== null ? ['tenant_id' => $account->tenant_id] : ['billing_account_id' => $account->id]),
            ],
        ];

        if ($trialDays > 0) {
            $subscriptionData['trial_end'] = (int) $expiresAt->addDays($trialDays)->timestamp;
            if (config('nvl-billing.trial.require_payment_method') === false) {
                $subscriptionData['trial_settings'] = ['end_behavior' => ['missing_payment_method' => 'cancel']];
            }
        }

        $session = Cashier::stripe()->checkout->sessions->create([
            'customer' => $customerId,
            'client_reference_id' => $account->tenant_id ?? $account->id,
            'mode' => 'subscription',
            'line_items' => [['price' => $price, 'quantity' => 1]],
            'subscription_data' => $subscriptionData,
            'payment_method_collection' => config('nvl-billing.trial.require_payment_method') === false && $trialDays > 0
                ? 'if_required'
                : 'always',
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            'expires_at' => (int) $expiresAt->timestamp,
        ], ['idempotency_key' => "{$attemptId}-checkout"]);

        if ($session->id === '' || ! is_string($session->url) || $session->url === '') {
            throw BillingException::because(BillingResponseCode::ProviderPayloadInvalid, 'Stripe did not return a hosted Checkout session.');
        }

        return ['id' => $session->id, 'url' => $session->url, 'expiresAt' => $expiresAt];
    }

    /** Create one hosted portal session for the tenant's Stripe customer. */
    public function portal(BillingAccount $account, string $returnUrl): string
    {
        if ($account->stripe_id === null || $account->provider_deleted_at !== null) {
            throw new InvalidArgumentException('A Stripe customer is required for the billing portal.');
        }

        $session = Cashier::stripe()->billingPortal->sessions->create([
            'customer' => $account->stripe_id,
            'return_url' => $returnUrl,
        ]);

        if ($session->url === '') {
            throw BillingException::because(BillingResponseCode::ProviderPayloadInvalid, 'Stripe did not return a billing portal URL.');
        }

        return $session->url;
    }

    /** Synchronize an authorized billing contact to an existing Stripe customer. */
    public function updateCustomer(BillingAccount $account, string $name, string $email): void
    {
        if ($account->stripe_id === null || $account->provider_deleted_at !== null) {
            throw new InvalidArgumentException('A Stripe customer is required to update its billing contact.');
        }

        $attributes = $name !== ''
            ? ['name' => $name, 'email' => $email]
            : ['email' => $email];

        Cashier::stripe()->customers->update($account->stripe_id, $attributes);
    }

    /** Create an idempotent replacement customer for an account whose earlier Stripe customer was deleted. */
    private function replaceDeletedCustomer(BillingAccount $account, string $attemptId): void
    {
        $options = [];
        $name = $account->stripeName();
        if (is_string($name) && $name !== '') {
            $options['name'] = $name;
        }
        $email = $account->stripeEmail();
        if ($email !== null && $email !== '') {
            $options['email'] = $email;
        }
        $phone = $account->stripePhone();
        if ($phone !== null && $phone !== '') {
            $options['phone'] = $phone;
        }
        $address = $this->stripeAddress($account->stripeAddress());
        if ($address !== []) {
            $options['address'] = $address;
        }
        $locales = $this->stripeLocales($account->stripePreferredLocales());
        if ($locales !== []) {
            $options['preferred_locales'] = $locales;
        }
        $metadata = $this->stripeMetadata($account->stripeMetadata());
        if ($metadata !== []) {
            $options['metadata'] = $metadata;
        }

        $customer = Cashier::stripe()->customers->create($options, ['idempotency_key' => "{$attemptId}-customer"]);
        if ($customer->id === '' || $customer->id === $account->stripe_id) {
            throw BillingException::because(BillingResponseCode::ProviderPayloadInvalid, 'Stripe did not return a replacement billing customer.');
        }

        $account->getConnection()->transaction(function () use ($account, $customer): void {
            $locked = BillingModelRegistry::accountQuery()->whereKey($account->id)->lockForUpdate()->firstOrFail();
            if ($locked->provider_deleted_at === null) {
                if ($locked->stripe_id !== $customer->id) {
                    throw BillingException::because(BillingResponseCode::ProviderIdentityMismatch, 'The billing customer was replaced concurrently.');
                }
                $account->setRawAttributes($locked->getAttributes(), true);

                return;
            }
            $locked->forceFill([
                'stripe_id' => $customer->id,
                'provider_deleted_at' => null,
                'provider_customer_updated_at' => null,
                'pm_type' => null,
                'pm_last_four' => null,
            ])->save();
            $account->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /**
     * Normalize optional Cashier customer address fields for Stripe creation.
     *
     * @param  array<mixed>  $address
     * @return array{city?: string, country?: string, line1?: string, line2?: string, postal_code?: string, state?: string}
     */
    private function stripeAddress(array $address): array
    {
        $normalized = [];
        foreach (['city', 'country', 'line1', 'line2', 'postal_code', 'state'] as $field) {
            $value = $address[$field] ?? null;
            if (is_string($value) && $value !== '') {
                $normalized[$field] = $value;
            }
        }

        return $normalized;
    }

    /**
     * Normalize optional Cashier preferred locales for Stripe creation.
     *
     * @param  array<mixed>|null  $locales
     * @return list<string>
     */
    private function stripeLocales(?array $locales): array
    {
        if ($locales === null) {
            return [];
        }

        $normalized = [];
        foreach ($locales as $locale) {
            if (is_string($locale) && $locale !== '') {
                $normalized[] = $locale;
            }
        }

        return $normalized;
    }

    /**
     * Normalize optional Cashier customer metadata for Stripe creation.
     *
     * @param  array<mixed>|null  $metadata
     * @return array<string, string>
     */
    private function stripeMetadata(?array $metadata): array
    {
        if ($metadata === null) {
            return [];
        }

        $normalized = [];
        foreach ($metadata as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $normalized[$key] = $value;
            }
        }

        return $normalized;
    }
}
