<?php

declare(strict_types=1);

namespace Nvl\Billing\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Nvl\Billing\Contracts\BillingGateway;
use Nvl\Billing\Contracts\BillingManagementAccess;
use Nvl\Billing\Enums\BillingResponseCode;
use Nvl\Billing\Exceptions\BillingException;
use Nvl\Support\Auth\CanonicalActorResolver;

/**
 * Creates a portal entry for an authorized tenant billing administrator.
 *
 * @api
 */
final readonly class BillingPortal
{
    /** Inject actor, permission, and Stripe boundaries. */
    public function __construct(
        private CanonicalActorResolver $actors,
        private BillingManagementAccess $management,
        private BillingGateway $gateway,
        private BillingReturnUrls $returnUrls,
    ) {}

    /** Return a hosted portal URL without exposing another owner's customer. */
    public function url(string $owner, Authenticatable $actor, string $returnUrl): string
    {
        if (config('nvl-billing.enabled') !== true) {
            throw BillingException::because(BillingResponseCode::FeatureDisabled, 'Billing is disabled.');
        }
        if (! Str::isUuid($owner)) {
            throw new InvalidArgumentException('A valid UUID billing owner identifier is required.');
        }

        $actor = $this->actors->resolve($actor);
        $this->management->assertCanManage($actor, $owner);
        $this->returnUrls->validate($returnUrl);
        $account = BillingModelRegistry::accountQuery()->where('tenant_id', $owner)->first();

        if ($account === null || $account->stripe_id === null || $account->provider_deleted_at !== null) {
            throw BillingException::because(BillingResponseCode::SubscriptionConflict, 'The tenant has no Stripe billing customer.');
        }

        return $this->gateway->portal($account, $returnUrl);
    }
}
