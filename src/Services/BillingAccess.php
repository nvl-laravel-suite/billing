<?php

declare(strict_types=1);

namespace Nvl\Billing\Services;

use Illuminate\Support\Str;
use InvalidArgumentException;
use Nvl\Billing\Catalog\PlanCatalog;
use Nvl\Billing\Enums\BillingResponseCode;
use Nvl\Billing\Exceptions\BillingException;
use Nvl\Billing\Models\BillingSubscriptionItem;

/**
 * Resolves tenant features and limits from Cashier's synchronized state.
 *
 * @phpstan-type BillingAccessState array{plan:string|null,state:string,features:list<string>,limits:array<string,int>}
 *
 * @api
 */
final readonly class BillingAccess
{
    /** Create the read-only access resolver with the configured Price catalog. */
    public function __construct(private PlanCatalog $catalog) {}

    /** Return one owner's effective access.
     * @return BillingAccessState
     */
    public function forOwner(string $owner): array
    {
        if (config('nvl-billing.enabled') !== true) {
            return $this->snapshot(null, 'disabled');
        }
        if (! Str::isUuid($owner)) {
            throw new InvalidArgumentException('A valid UUID billing owner identifier is required.');
        }

        $account = BillingModelRegistry::accountQuery()->where('tenant_id', $owner)->first();
        if ($account === null || $account->provider_deleted_at !== null) {
            return $this->snapshot(null, 'free');
        }

        $type = config('nvl-billing.subscription_type', 'default');
        if (! is_string($type) || $type === '') {
            throw BillingException::because(BillingResponseCode::InvalidConfiguration, 'billing.subscription_type must be a nonempty string.');
        }

        $subscriptions = BillingModelRegistry::subscriptionQuery()->where('billing_account_id', $account->id)->where('type', $type);
        $subscription = (clone $subscriptions)
            ->whereIn('stripe_status', ['active', 'trialing'])
            ->latest('created_at')
            ->first();
        $subscription ??= (clone $subscriptions)
            ->where('stripe_status', 'canceled')
            ->where('ends_at', '>', now())
            ->latest('created_at')
            ->first();
        $subscription ??= $subscriptions->latest('created_at')->first();
        if ($subscription === null) {
            return $this->snapshot(null, 'free');
        }

        $state = $subscription->stripe_status;
        $withinTerm = $subscription->ends_at === null || $subscription->ends_at->isFuture();
        $allowedState = in_array($state, ['active', 'trialing'], true)
            || ($state === 'canceled' && $subscription->ends_at?->isFuture() === true);

        if (! $withinTerm || ! $allowedState) {
            return $this->snapshot(null, $state);
        }

        $items = $subscription->items;
        if ($items->count() !== 1) {
            return $this->snapshot(null, 'unsupported_items');
        }

        $item = $items->first();
        if (! $item instanceof BillingSubscriptionItem) {
            throw BillingException::because(BillingResponseCode::InvalidConfiguration, 'Cashier is not using the Billing subscription item model.');
        }

        $plan = $this->catalog->planForPrice($item->stripe_price);

        return $this->snapshot($plan, $state);
    }

    /** Resolve one configured plan's feature policy.
     * @return BillingAccessState
     */
    private function snapshot(?string $plan, string $state): array
    {
        $path = $plan === null ? 'nvl-billing.access.free' : "nvl-billing.access.plans.{$plan}";
        $policy = config($path, []);
        if (! is_array($policy)) {
            throw BillingException::because(BillingResponseCode::InvalidConfiguration, 'Billing access policy must be an array.');
        }

        $features = $policy['features'] ?? [];
        $limits = $policy['limits'] ?? [];
        if (! is_array($features) || ! array_is_list($features) || ! is_array($limits)) {
            throw BillingException::because(BillingResponseCode::InvalidConfiguration, 'Billing access features and limits must be native lists and maps.');
        }
        $validatedFeatures = [];
        foreach ($features as $feature) {
            if (! is_string($feature) || trim($feature) === '') {
                throw BillingException::because(BillingResponseCode::InvalidConfiguration, 'Billing access features must be nonempty strings.');
            }
            $validatedFeatures[] = $feature;
        }
        $validatedLimits = [];
        foreach ($limits as $name => $limit) {
            if (! is_string($name) || trim($name) === '' || ! is_int($limit)) {
                throw BillingException::because(BillingResponseCode::InvalidConfiguration, 'Billing access limits must map names to integers.');
            }
            $validatedLimits[$name] = $limit;
        }

        return ['plan' => $plan, 'state' => $state, 'features' => $validatedFeatures, 'limits' => $validatedLimits];
    }
}
