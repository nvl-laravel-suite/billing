<?php

declare(strict_types=1);

namespace Nvl\Billing\Services;

use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Nvl\Billing\Catalog\PlanCatalog;
use Nvl\Billing\Contracts\BillingGateway;
use Nvl\Billing\Contracts\BillingManagementAccess;
use Nvl\Billing\Enums\BillingResponseCode;
use Nvl\Billing\Exceptions\BillingException;
use Nvl\Billing\Models\BillingAccount;
use Nvl\Support\Auth\CanonicalActorResolver;

/**
 * Starts one owner's hosted subscription Checkout without duplicate sessions.
 *
 * @api
 *
 * @phpstan-import-type CheckoutSession from BillingGateway
 */
final readonly class BillingCheckout
{
    /** Maximum reservation iterations allowed to reconcile and synchronize concurrent account changes. */
    private const int MAX_RETRIES = 5;

    /** Inject the actor, permission, catalog, and Stripe boundaries. */
    public function __construct(
        private CanonicalActorResolver $actors,
        private BillingManagementAccess $management,
        private PlanCatalog $catalog,
        private BillingGateway $gateway,
        private BillingReturnUrls $returnUrls,
        private ?BillingEvents $events = null,
    ) {}

    /**
     * Start or recover the same owner's immutable Checkout request.
     *
     * @return CheckoutSession
     *
     * @throws DomainException When the owner has a subscription or a different pending request
     * @throws InvalidArgumentException When checkout input is invalid
     */
    public function start(
        string $owner,
        Authenticatable $actor,
        string $billingEmail,
        string $plan,
        string $interval,
        string $successUrl,
        string $cancelUrl,
    ): array {
        if (config('nvl-billing.enabled') !== true) {
            throw BillingException::because(BillingResponseCode::FeatureDisabled, 'Billing is disabled.');
        }
        if (! Str::isUuid($owner)) {
            throw new InvalidArgumentException('A valid UUID billing owner identifier is required.');
        }
        if ((BillingModelRegistry::newAccount())->getConnection()->transactionLevel() !== 0) {
            throw new DomainException('Billing checkout must start outside a database transaction.');
        }

        $actor = $this->actors->resolve($actor);
        $this->management->assertCanManage($actor, $owner);
        $this->returnUrls->validate($successUrl, $cancelUrl);

        $billingEmail = trim($billingEmail);
        if (strlen($billingEmail) > 255 || filter_var($billingEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('A valid billing email is required.');
        }

        $price = $this->catalog->priceFor($plan, $interval);
        $account = $this->accountFor($owner, $billingEmail);
        $request = ['email' => $billingEmail, 'plan' => $plan, 'interval' => $interval, 'successUrl' => $successUrl, 'cancelUrl' => $cancelUrl];
        $reconciledCustomer = null;
        $synchronizedContact = null;

        $attempt = null;
        for ($iteration = 0; $iteration < self::MAX_RETRIES; $iteration++) {
            $step = DB::connection($account->getConnectionName())->transaction(
                fn (): array => $this->reserveAttempt($account, $price, $request, $reconciledCustomer, $synchronizedContact),
            );

            if ($step['action'] === 'reconcile') {
                $reconciledCustomer = $step['customerId'];
                $this->reconciler()->reconcile($owner);

                continue;
            }

            if ($step['action'] === 'sync_email') {
                $synchronizedContact = $step['contact'];
                $this->gateway->updateCustomer($step['account'], $step['account']->name ?? '', $billingEmail);

                continue;
            }

            $attempt = $step;
            break;
        }

        if ($attempt === null) {
            throw BillingException::because(BillingResponseCode::ReconciliationRequired, 'Billing account changed concurrently during checkout preparation; retry with current state.');
        }

        if ($attempt['session'] !== null) {
            return $attempt['session'];
        }

        $session = $this->gateway->checkout(
            $attempt['account'],
            $price,
            $attempt['trialDays'],
            $successUrl,
            $cancelUrl,
            $attempt['expiresAt'],
            $attempt['id'],
        );

        $account->getConnection()->transaction(function () use ($account, $attempt, $session): void {
            $updated = BillingModelRegistry::accountQuery()->whereKey($account->id)
                ->where('pending_checkout_attempt_id', $attempt['id'])
                ->whereNull('pending_checkout_session_id')
                ->update([
                    'pending_checkout_session_id' => $session['id'],
                    'pending_checkout_url' => $session['url'],
                ]);
            if ($updated === 1) {
                ($this->events ?? BillingEvents::current())->checkoutStarted($account, $attempt['id'], $session['id']);
            }
        });

        return $session;
    }

    /** Create the unique owner account, recovering a competing insert. */
    private function accountFor(string $owner, string $email): BillingAccount
    {
        try {
            return BillingModelRegistry::newAccount()->getConnection()->transaction(function () use ($owner, $email): BillingAccount {
                $account = BillingModelRegistry::accountQuery()->firstOrCreate(['tenant_id' => $owner], ['email' => $email]);
                if ($account->wasRecentlyCreated) {
                    ($this->events ?? BillingEvents::current())->accountChanged($account, 'created');
                }

                return $account;
            });
        } catch (UniqueConstraintViolationException) {
            return BillingModelRegistry::accountQuery()->where('tenant_id', $owner)->firstOrFail();
        }
    }

    /** Reserve or recover an attempt while the owner account row is locked.
     * @param  array{email:string,plan:string,interval:string,successUrl:string,cancelUrl:string}  $request
     * @param  array{stripe_id:mixed,provider_deleted_at:int|null,name:mixed,email:mixed}|null  $synchronizedContact
     * @return array{action:'reconcile',customerId:string}|array{action:'sync_email',account:BillingAccount,contact:array{stripe_id:mixed,provider_deleted_at:int|null,name:mixed,email:mixed}}|array{action:'ready',account:BillingAccount,id:string,price:string,trialDays:int,expiresAt:CarbonImmutable,session:CheckoutSession|null}
     */
    private function reserveAttempt(
        BillingAccount $account,
        string $price,
        array $request,
        ?string $reconciledCustomer,
        ?array $synchronizedContact,
    ): array {
        $account = BillingModelRegistry::accountQuery()->whereKey($account->id)->lockForUpdate()->firstOrFail();
        $type = config('nvl-billing.subscription_type', 'default');
        if (! is_string($type) || $type === '') {
            throw BillingException::because(BillingResponseCode::InvalidConfiguration, 'billing.subscription_type must be a nonempty string.');
        }

        $hasExistingSubscription = BillingModelRegistry::subscriptionQuery()
            ->where('billing_account_id', $account->id)
            ->where('type', $type)
            ->where(function ($query): void {
                $query->whereIn('stripe_status', ['active', 'trialing', 'incomplete', 'past_due', 'paused', 'unpaid'])
                    ->orWhere('ends_at', '>', now());
            })
            ->exists();
        if ($hasExistingSubscription) {
            throw BillingException::because(BillingResponseCode::SubscriptionConflict, 'The tenant already has a subscription; use the billing portal.');
        }

        $expiry = $account->pending_checkout_expires_at;
        $hasConsumedTrial = $this->hasConsumedTrial($account);
        $pendingTrialInvalidated = $hasConsumedTrial && ($account->pending_checkout_trial_days ?? 0) > 0;
        if ($account->pending_checkout_attempt_id !== null && $expiry?->isFuture() === true && ! $pendingTrialInvalidated) {
            if ($account->pending_checkout_price !== $price) {
                throw BillingException::because(BillingResponseCode::CheckoutConflict, 'A Checkout for another plan is already pending.');
            }
            $requestHash = $this->requestHash($account, $price, $account->pending_checkout_trial_days ?? 0, $expiry, $type, $request);
            if ($account->pending_checkout_request_hash === null || ! hash_equals($account->pending_checkout_request_hash, $requestHash)) {
                throw BillingException::because(BillingResponseCode::CheckoutConflict, 'A Checkout with different or unverified request inputs is already pending; retry its original inputs or wait for expiry.');
            }

            $session = $account->pending_checkout_session_id !== null && $account->pending_checkout_url !== null
                ? ['id' => $account->pending_checkout_session_id, 'url' => $account->pending_checkout_url, 'expiresAt' => $expiry]
                : null;

            return ['action' => 'ready', 'account' => $account, 'id' => $account->pending_checkout_attempt_id, 'price' => $price, 'trialDays' => $account->pending_checkout_trial_days ?? 0, 'expiresAt' => $expiry, 'session' => $session];
        }

        $configuredTrialDays = $this->configuredTrialDays();

        if ($account->stripe_id !== null && $account->provider_deleted_at === null && $reconciledCustomer !== $account->stripe_id) {
            return ['action' => 'reconcile', 'customerId' => $account->stripe_id];
        }

        $emailChanged = $account->email !== $request['email'];
        if ($emailChanged && $account->stripe_id !== null && $account->provider_deleted_at === null) {
            $contact = $this->contact($account);
            if ($contact !== $synchronizedContact) {
                return ['action' => 'sync_email', 'account' => $account, 'contact' => $contact];
            }
        }

        $trialConsumedNow = $hasConsumedTrial && $account->trial_consumed_at === null;
        if ($trialConsumedNow) {
            $account->trial_consumed_at = now();
        }
        if ($emailChanged) {
            $account->email = $request['email'];
        }

        $expiresAt = CarbonImmutable::now()->addHours(2)->startOfSecond();
        $attemptId = (string) Str::uuid();
        $trialDays = $hasConsumedTrial ? 0 : $configuredTrialDays;
        $account->forceFill([
            'pending_checkout_attempt_id' => $attemptId,
            'pending_checkout_price' => $price,
            'pending_checkout_expires_at' => $expiresAt,
            'pending_checkout_trial_days' => $trialDays,
            'pending_checkout_request_hash' => $this->requestHash($account, $price, $trialDays, $expiresAt, $type, $request),
            'pending_checkout_session_id' => null,
            'pending_checkout_url' => null,
        ])->save();

        $events = $this->events ?? BillingEvents::current();
        if ($trialConsumedNow) {
            $events->accountChanged($account, 'trial_consumed');
        }
        if ($emailChanged) {
            $events->accountChanged($account, 'contact_updated');
        }

        return ['action' => 'ready', 'account' => $account, 'id' => $attemptId, 'price' => $price, 'trialDays' => $trialDays, 'expiresAt' => $expiresAt, 'session' => null];
    }

    /**
     * Frame immutable request and gateway configuration inputs without retaining URLs.
     * The provider may create stripe_id while recovering this same account/attempt.
     *
     * @param  array{email:string,plan:string,interval:string,successUrl:string,cancelUrl:string}  $request
     */
    private function requestHash(BillingAccount $account, string $price, int $trialDays, CarbonImmutable $expiresAt, string $subscriptionType, array $request): string
    {
        return hash('sha256', serialize([
            'version' => 1,
            'account' => $account->id,
            'tenant' => $account->tenant_id,
            'contact' => ['email' => $account->email, 'name' => $account->name],
            'request' => $request,
            'price' => $price,
            'trialDays' => $trialDays,
            'expiresAt' => $expiresAt->timestamp,
            'subscriptionType' => $subscriptionType,
            'requirePaymentMethod' => config('nvl-billing.trial.require_payment_method') !== false,
        ]));
    }

    /** Validate the configured trial duration before making provider calls. */
    private function configuredTrialDays(): int
    {
        $days = config('nvl-billing.trial.days', 0);
        if (! is_int($days) || ($days !== 0 && $days < 2)) {
            throw BillingException::because(BillingResponseCode::InvalidConfiguration, 'billing.trial.days must be zero or at least two.');
        }

        return $days;
    }

    /** Return whether this owner has already consumed their one-use trial. */
    private function hasConsumedTrial(BillingAccount $account): bool
    {
        if ($account->trial_consumed_at !== null) {
            return true;
        }

        return BillingModelRegistry::subscriptionQuery()
            ->where('billing_account_id', $account->id)
            ->where(static function ($query): void {
                $query->whereNotNull('trial_ends_at')
                    ->orWhere('stripe_status', 'trialing');
            })
            ->exists();
    }

    /**
     * Capture the provider identity and contact a remote email update was based on.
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

    /** Resolve the authoritative reconciler without changing the public checkout constructor. */
    private function reconciler(): BillingReconciler
    {
        return Container::getInstance()->make(BillingReconciler::class);
    }
}
