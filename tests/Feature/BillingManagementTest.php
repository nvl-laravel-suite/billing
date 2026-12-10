<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Nvl\Billing\Contracts\BillingGateway;
use Nvl\Billing\Contracts\BillingManagementAccess;
use Nvl\Billing\Events\BillingAccountChanged;
use Nvl\Billing\Exceptions\BillingException;
use Nvl\Billing\Models\BillingAccount;
use Nvl\Billing\Models\BillingSubscription;
use Nvl\Billing\Services\BillingCheckout;
use Nvl\Billing\Services\BillingContacts;
use Nvl\Billing\Services\BillingPortal;
use Nvl\Billing\Services\BillingWebhooks;
use Nvl\Billing\Testing\FakeBillingGateway;
use Nvl\Billing\Testing\FakeSubscriptionReader;
use Nvl\Billing\Tests\Fixtures\BillingTestActor;
use Nvl\Support\Exceptions\BindingRequiredException;

it('binds cached and recoverable checkout attempts to their complete original request', function (bool $cached, string $changed): void {
    config(['nvl-billing.trial.days' => 14, 'nvl-billing.subscription_type' => 'default', 'nvl-billing.trial.require_payment_method' => true]);
    app()->instance(BillingManagementAccess::class, new class implements BillingManagementAccess
    {
        public function assertCanManage(Authenticatable $actor, string $owner): void {}
    });
    $session = ['id' => 'cs_replay', 'url' => 'https://checkout.stripe.test/replay', 'expiresAt' => CarbonImmutable::now()->addHours(2)];
    $gateway = FakeBillingGateway::fake(app());
    if ($cached) {
        $gateway->willReturn('checkout', $session);
    } else {
        $gateway->willThrow('checkout', new RuntimeException('Provider outcome unknown'));
        $gateway->willReturn('checkout', $session);
    }
    $checkout = app(BillingCheckout::class);
    $start = fn (string $email = 'billing@example.test', string $success = 'https://app.test/success', string $cancel = 'https://app.test/cancel'): array => $checkout->start(billingOwnerId(), billingActor(), $email, 'pro', 'monthly', $success, $cancel);
    if ($cached) {
        $start();
    } else {
        expect(fn () => $start())->toThrow(RuntimeException::class, 'outcome unknown');
    }
    $account = BillingAccount::query()->sole();
    $original = $account->getRawOriginal();
    if ($changed === 'subscription_type') {
        config(['nvl-billing.subscription_type' => 'other']);
    } elseif ($changed === 'payment_method') {
        config(['nvl-billing.trial.require_payment_method' => false]);
    }
    $request = match ($changed) {
        'success' => fn (): array => $start(success: 'https://app.test/other-success'),
        'cancel' => fn (): array => $start(cancel: 'https://app.test/other-cancel'),
        'email' => fn (): array => $start(email: 'other@example.test'),
        default => fn (): array => $start(),
    };
    expect($request)->toThrow(function (BillingException $exception): void {
        expect($exception->responseCode())->toBe('checkout_conflict');
    })->and($gateway->calls('checkout'))->toHaveCount(1)
        ->and($account->fresh()->getRawOriginal())->toBe($original);

    config(['nvl-billing.subscription_type' => 'default', 'nvl-billing.trial.require_payment_method' => true]);
    expect($start()['id'])->toBe('cs_replay')
        ->and($gateway->calls('checkout'))->toHaveCount($cached ? 1 : 2);
    if (! $cached) {
        expect($gateway->calls('checkout')[1]->arguments['attemptId'])->toBe($gateway->calls('checkout')[0]->arguments['attemptId']);
    }
})->with([false, true])->with(['success', 'cancel', 'email', 'subscription_type', 'payment_method']);

it('rejects unsafe billing return URLs before creating accounts or calling gateways', function (string $url): void {
    $access = Mockery::mock(BillingManagementAccess::class);
    $access->shouldReceive('assertCanManage');
    app()->instance(BillingManagementAccess::class, $access);
    app()->instance(BillingGateway::class, Mockery::mock(BillingGateway::class));
    $owner = billingOwnerId(7);
    $actor = billingActor();
    expect(fn () => app(BillingCheckout::class)->start($owner, $actor, 'billing@example.test', 'pro', 'monthly', $url, 'https://app.test/cancel'))->toThrow(InvalidArgumentException::class);
    expect(fn () => app(BillingCheckout::class)->start($owner, $actor, 'billing@example.test', 'pro', 'monthly', 'https://app.test/success', $url))->toThrow(InvalidArgumentException::class);
    expect(BillingAccount::query()->count())->toBe(0);
    BillingAccount::query()->forceCreate(['tenant_id' => $owner, 'email' => 'billing@example.test', 'stripe_id' => 'cus_return']);
    expect(fn () => app(BillingPortal::class)->url($owner, $actor, $url))->toThrow(InvalidArgumentException::class);
})->with(['http://app.test/return', 'https://evil.test/return', 'https://app.test.evil.test', 'https://user:secret@app.test', '//app.test/path', 'https://app.test:444/path']);

it('refuses unverified historical checkout attempts until expiry without reusing their provider key', function (): void {
    app()->instance(BillingManagementAccess::class, new class implements BillingManagementAccess
    {
        public function assertCanManage(Authenticatable $actor, string $owner): void {}
    });
    $gateway = FakeBillingGateway::fake(app())->willReturn('checkout', [
        'id' => 'cs_original', 'url' => 'https://checkout.stripe.test/original', 'expiresAt' => CarbonImmutable::now()->addHours(2),
    ])->willReturn('checkout', [
        'id' => 'cs_after_expiry', 'url' => 'https://checkout.stripe.test/after-expiry', 'expiresAt' => CarbonImmutable::now()->addHours(5),
    ]);
    $checkout = app(BillingCheckout::class);
    $start = fn (string $success = 'https://app.test/success'): array => $checkout->start(billingOwnerId(), billingActor(), 'billing@example.test', 'pro', 'monthly', $success, 'https://app.test/cancel');
    $start();
    $account = BillingAccount::query()->sole();
    $originalAttempt = $account->pending_checkout_attempt_id;
    $account->forceFill(['pending_checkout_request_hash' => null])->save();

    expect(fn () => $start())->toThrow(BillingException::class, 'unverified')
        ->and($gateway->calls('checkout'))->toHaveCount(1)
        ->and($account->fresh()->pending_checkout_attempt_id)->toBe($originalAttempt);
    try {
        $this->travel(3)->hours();
        expect($start('https://app.test/new-success')['id'])->toBe('cs_after_expiry')
            ->and($account->fresh()->pending_checkout_attempt_id)->not->toBe($originalAttempt)
            ->and($account->fresh()->pending_checkout_request_hash)->toHaveLength(64)
            ->and($gateway->calls('checkout'))->toHaveCount(2);
    } finally {
        $this->travelBack();
    }
});

it('recovers the original request after its provider customer was created during an uncertain attempt', function (): void {
    app()->instance(BillingManagementAccess::class, new class implements BillingManagementAccess
    {
        public function assertCanManage(Authenticatable $actor, string $owner): void {}
    });
    $attempts = [];
    $gateway = Mockery::mock(BillingGateway::class);
    $gateway->shouldReceive('checkout')->twice()->andReturnUsing(function (BillingAccount $account, string $price, int $trialDays, string $successUrl, string $cancelUrl, CarbonImmutable $expiresAt, string $attemptId) use (&$attempts): array {
        $attempts[] = $attemptId;
        if (count($attempts) === 1) {
            $account->forceFill(['stripe_id' => 'cus_created_during_attempt'])->save();
            throw new RuntimeException('Provider outcome unknown');
        }
        expect($account->stripe_id)->toBe('cus_created_during_attempt');

        return ['id' => 'cs_recovered_customer', 'url' => 'https://checkout.stripe.test/recovered-customer', 'expiresAt' => $expiresAt];
    });
    app()->instance(BillingGateway::class, $gateway);
    $start = fn (): array => app(BillingCheckout::class)->start(billingOwnerId(), billingActor(), 'billing@example.test', 'pro', 'monthly', 'https://app.test/success', 'https://app.test/cancel');

    expect($start)->toThrow(RuntimeException::class, 'outcome unknown');
    expect($start()['id'])->toBe('cs_recovered_customer')->and($attempts)->toHaveCount(2)
        ->and($attempts[1])->toBe($attempts[0]);
});

it('retains checkout expiry identity when PostgreSQL uses a nonUTC session timezone', function (string $timezone): void {
    $connection = (new BillingAccount)->getConnection();
    if ($connection->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('PostgreSQL session-timezone storage regression.');
    }
    $original = $connection->scalar('SHOW TimeZone');
    try {
        $connection->selectOne("SELECT set_config('TimeZone', ?, false)", [$timezone]);
        app()->instance(BillingManagementAccess::class, new class implements BillingManagementAccess
        {
            public function assertCanManage(Authenticatable $actor, string $owner): void {}
        });
        $gateway = FakeBillingGateway::fake(app())->willThrow('checkout', new RuntimeException('Provider outcome unknown'))
            ->willReturn('checkout', ['id' => 'cs_timezone_recovered', 'url' => 'https://checkout.stripe.test/timezone', 'expiresAt' => CarbonImmutable::now()->addHours(2)]);
        $start = fn (): array => app(BillingCheckout::class)->start(billingOwnerId(), billingActor(), 'billing@example.test', 'pro', 'monthly', 'https://app.test/success', 'https://app.test/cancel');
        expect($start)->toThrow(RuntimeException::class, 'outcome unknown');
        expect(BillingAccount::query()->sole()->pending_checkout_expires_at?->timestamp)->toBe($gateway->calls('checkout')[0]->arguments['expiresAt']->timestamp)
            ->and($start()['id'])->toBe('cs_timezone_recovered')
            ->and($gateway->calls('checkout')[1]->arguments['attemptId'])->toBe($gateway->calls('checkout')[0]->arguments['attemptId']);
    } finally {
        $connection->selectOne("SELECT set_config('TimeZone', ?, false)", [$original]);
    }
})->with(['Europe/Sofia', 'America/New_York']);

it('uses fresh persisted actor facts before billing management policies', function (string $operation): void {
    $owner = billingOwnerId(7);
    BillingAccount::query()->forceCreate(['tenant_id' => $owner, 'email' => 'billing@example.test', 'stripe_id' => 'cus_actor']);
    $actor = billingActor();
    $actor->name = 'Forged administrator';
    app()->instance(BillingManagementAccess::class, new class implements BillingManagementAccess
    {
        public function assertCanManage(Authenticatable $actor, string $owner): void
        {
            if (! $actor instanceof BillingTestActor || $actor->name !== 'Forged administrator') {
                throw new AuthorizationException;
            }
        }
    });
    app()->instance(BillingGateway::class, Mockery::mock(BillingGateway::class));
    expect(fn () => match ($operation) {
        'checkout' => app(BillingCheckout::class)->start($owner, $actor, 'billing@example.test', 'pro', 'monthly', 'https://app.test/success', 'https://app.test/cancel'),
        'contact' => app(BillingContacts::class)->update($owner, $actor, 'Changed', 'changed@example.test'),
        'portal' => app(BillingPortal::class)->url($owner, $actor, 'https://app.test/billing'),
    })->toThrow(AuthorizationException::class);
})->with(['checkout', 'contact', 'portal']);

it('authorizes one checkout attempt and reuses its pending session', function (): void {
    config()->set('nvl-billing.prices', ['pro' => ['monthly' => 'price_pro_month']]);
    config()->set('nvl-billing.trial.days', 14);
    $tenantId = billingOwnerId(7);
    $actor = billingActor();
    app()->instance(BillingManagementAccess::class, new class implements BillingManagementAccess
    {
        public function assertCanManage(Authenticatable $actor, string $owner): void {}
    });
    $gateway = new class implements BillingGateway
    {
        public int $checkoutCalls = 0;

        public int $lastTrialDays = -1;

        public function checkout(BillingAccount $account, string $price, int $trialDays, string $successUrl, string $cancelUrl, CarbonImmutable $expiresAt, string $attemptId): array
        {
            $this->checkoutCalls++;
            $this->lastTrialDays = $trialDays;

            return ['id' => 'cs_test', 'url' => 'https://checkout.stripe.test/session', 'expiresAt' => $expiresAt];
        }

        public function portal(BillingAccount $account, string $returnUrl): string
        {
            return 'https://billing.stripe.test/portal';
        }

        public function updateCustomer(BillingAccount $account, string $name, string $email): void {}
    };
    app()->instance(BillingGateway::class, $gateway);
    $checkout = app(BillingCheckout::class);
    $first = $checkout->start($tenantId, $actor, 'billing@example.test', 'pro', 'monthly', 'https://app.test/success', 'https://app.test/cancel');
    $second = $checkout->start($tenantId, $actor, 'billing@example.test', 'pro', 'monthly', 'https://app.test/success', 'https://app.test/cancel');
    expect($first['url'])->toBe($second['url'])->and($gateway->checkoutCalls)->toBe(1)->and($gateway->lastTrialDays)->toBe(14)->and(BillingAccount::query()->where('tenant_id', $tenantId)->count())->toBe(1);
});

it('denies billing management until the host supplies an authorization adapter', function (): void {
    config()->set('nvl-billing.prices', ['pro' => ['monthly' => 'price_pro_month']]);
    expect(fn () => app(BillingCheckout::class)->start(billingOwnerId(7), billingActor(), 'billing@example.test', 'pro', 'monthly', 'https://app.test/success', 'https://app.test/cancel'))->toThrow(BindingRequiredException::class);
});

it('creates a portal entry only for an authorized tenant with a Stripe customer', function (): void {
    $tenantId = billingOwnerId(7);
    $actor = billingActor();
    BillingAccount::query()->forceCreate(['tenant_id' => $tenantId, 'email' => 'billing@example.test', 'stripe_id' => 'cus_test']);
    app()->instance(BillingManagementAccess::class, new class implements BillingManagementAccess
    {
        public function assertCanManage(Authenticatable $actor, string $owner): void {}
    });
    app()->instance(BillingGateway::class, new class implements BillingGateway
    {
        public function checkout(BillingAccount $account, string $price, int $trialDays, string $successUrl, string $cancelUrl, CarbonImmutable $expiresAt, string $attemptId): array
        {
            throw new LogicException('Checkout should not be called.');
        }

        public function portal(BillingAccount $account, string $returnUrl): string
        {
            return 'https://billing.stripe.test/portal';
        }

        public function updateCustomer(BillingAccount $account, string $name, string $email): void {}
    });
    expect(app(BillingPortal::class)->url($tenantId, $actor, 'https://app.test/billing'))->toBe('https://billing.stripe.test/portal');
});

it('rejects disabled billing and invalid checkout email', function (): void {
    config()->set('nvl-billing.prices', ['pro' => ['monthly' => 'price_pro_month']]);
    $tenantId = billingOwnerId(7);
    $actor = billingActor();
    app()->instance(BillingManagementAccess::class, new class implements BillingManagementAccess
    {
        public function assertCanManage(Authenticatable $actor, string $owner): void {}
    });
    $checkout = app(BillingCheckout::class);
    $start = fn (string $email): array => $checkout->start($tenantId, $actor, $email, 'pro', 'monthly', 'https://app.test/success', 'https://app.test/cancel');
    config()->set('nvl-billing.enabled', false);
    expect(fn () => $start('billing@example.test'))->toThrow(function (BillingException $failure): void {
        expect($failure)->toBeInstanceOf(DomainException::class)->and($failure->responseCode())->toBe('feature_disabled')->and($failure->suggestedStatus())->toBe(404)->and($failure->getMessage())->toContain('Billing is disabled.');
    });
    config()->set('nvl-billing.enabled', true);
    expect(fn () => $start('invalid'))->toThrow(InvalidArgumentException::class, 'A valid billing email');
});

it('blocks duplicate subscriptions and conflicting pending checkouts', function (): void {
    config()->set('nvl-billing.prices', ['pro' => ['monthly' => 'price_pro_month', 'yearly' => 'price_pro_year']]);
    $tenantId = billingOwnerId(7);
    $account = BillingAccount::query()->create(['tenant_id' => $tenantId, 'email' => 'billing@example.test']);
    app()->instance(BillingManagementAccess::class, new class implements BillingManagementAccess
    {
        public function assertCanManage(Authenticatable $actor, string $owner): void {}
    });
    $checkout = app(BillingCheckout::class);
    $start = fn (): array => $checkout->start($tenantId, billingActor(), 'billing@example.test', 'pro', 'monthly', 'https://app.test/success', 'https://app.test/cancel');
    $subscription = BillingSubscription::factory()->forAccount($account)->create(['type' => 'default', 'stripe_id' => 'sub_existing', 'stripe_status' => 'active']);
    expect($start)->toThrow(function (BillingException $failure): void {
        expect($failure)->toBeInstanceOf(DomainException::class)->and($failure->responseCode())->toBe('subscription_conflict')->and($failure->suggestedStatus())->toBe(409)->and($failure->getMessage())->toContain('already has a subscription');
    });
    $subscription->delete();
    $account->forceFill(['pending_checkout_attempt_id' => 'ffffffff-ffff-4fff-8fff-ffffffffffff', 'pending_checkout_price' => 'price_pro_year', 'pending_checkout_expires_at' => now()->addHour()])->save();
    expect($start)->toThrow(function (BillingException $failure): void {
        expect($failure)->toBeInstanceOf(DomainException::class)->and($failure->responseCode())->toBe('checkout_conflict')->and($failure->suggestedStatus())->toBe(409)->and($failure->getMessage())->toContain('another plan is already pending');
    });
    $account->forceFill(['pending_checkout_attempt_id' => null])->save();
    config()->set('nvl-billing.trial.days', 1);
    try {
        $start();
        $this->fail('Expected invalid Billing configuration.');
    } catch (BillingException $exception) {
        expect($exception->responseCode())->toBe('invalid_configuration')->and($exception->suggestedStatus())->toBe(500);
    }
});

it('blocks another checkout while an unresolved subscription is stored', function (string $status, bool $blocked): void {
    config()->set('nvl-billing.prices', ['pro' => ['monthly' => 'price_pro_month']]);
    $owner = billingOwnerId(7);
    $account = BillingAccount::query()->create(['tenant_id' => $owner, 'email' => 'billing@example.test']);
    app()->instance(BillingManagementAccess::class, new class implements BillingManagementAccess
    {
        public function assertCanManage(Authenticatable $actor, string $owner): void {}
    });
    BillingSubscription::factory()->forAccount($account)->create(['type' => 'default', 'stripe_id' => 'sub_'.$status, 'stripe_status' => $status, 'ends_at' => null]);
    $gateway = FakeBillingGateway::fake(app())->willReturn('checkout', ['id' => 'cs_after_'.$status, 'url' => 'https://example.test/checkout', 'expiresAt' => CarbonImmutable::now()->addHour()]);
    $start = fn (): array => app(BillingCheckout::class)->start($owner, billingActor(), 'billing@example.test', 'pro', 'monthly', 'https://app.test/success', 'https://app.test/cancel');

    if ($blocked) {
        expect($start)->toThrow(function (BillingException $failure): void {
            expect($failure->responseCode())->toBe('subscription_conflict');
        });
        expect($account->fresh()->pending_checkout_attempt_id)->toBeNull()
            ->and($gateway->calls('checkout'))->toBe([]);

        return;
    }
    $start();
    expect($account->fresh()->pending_checkout_attempt_id)->not->toBeNull()
        ->and($gateway->calls('checkout'))->toHaveCount(1);
})->with([
    'incomplete' => ['incomplete', true],
    'incomplete expired' => ['incomplete_expired', false],
]);

it('reconciles an existing Stripe customer before starting a new checkout so a delayed webhook cannot grant a second trial', function (string $scenario): void {
    config()->set('nvl-billing.prices', ['pro' => ['monthly' => 'price_pro_month']]);
    config()->set('nvl-billing.trial.days', 14);
    app()->instance(BillingManagementAccess::class, new class implements BillingManagementAccess
    {
        public function assertCanManage(Authenticatable $actor, string $owner): void {}
    });

    $owner = billingOwnerId(7);
    $account = BillingAccount::query()->forceCreate([
        'tenant_id' => $owner,
        'email' => 'billing@example.test',
        'stripe_id' => 'cus_delayed_webhook',
        'pending_checkout_attempt_id' => '11111111-1111-4111-8111-111111111111',
        'pending_checkout_price' => 'price_pro_month',
        'pending_checkout_expires_at' => CarbonImmutable::now()->subMinute(),
        'pending_checkout_trial_days' => 14,
    ]);

    $remote = match ($scenario) {
        'active_trial' => [[
            'id' => 'sub_delayed_trial',
            'customer' => 'cus_delayed_webhook',
            'status' => 'trialing',
            'trial_start' => now()->subHours(3)->timestamp,
            'trial_end' => now()->addDays(14)->timestamp,
            'metadata' => ['type' => 'default'],
            'items' => ['data' => [['id' => 'si_delayed_trial', 'price' => ['id' => 'price_pro_month', 'product' => 'prod_pro'], 'quantity' => 1]]],
        ]],
        'canceled_trial' => [[
            'id' => 'sub_canceled_trial',
            'customer' => 'cus_delayed_webhook',
            'status' => 'canceled',
            'ended_at' => now()->subHour()->timestamp,
            'trial_start' => now()->subHours(3)->timestamp,
            'trial_end' => now()->addDays(14)->timestamp,
            'metadata' => ['type' => 'default'],
            'items' => ['data' => [['id' => 'si_canceled_trial', 'price' => ['id' => 'price_pro_month', 'product' => 'prod_pro'], 'quantity' => 1]]],
        ]],
        'abandoned_checkout' => [],
    };

    $reader = FakeSubscriptionReader::fake(app())->willReturn('forCustomer', $remote);
    $gateway = FakeBillingGateway::fake(app())->willReturn('checkout', [
        'id' => 'cs_second_attempt',
        'url' => 'https://checkout.stripe.test/second',
        'expiresAt' => CarbonImmutable::now()->addHours(2),
    ]);

    $start = fn (): array => app(BillingCheckout::class)->start(
        $owner,
        billingActor(),
        'billing@example.test',
        'pro',
        'monthly',
        'https://app.test/success',
        'https://app.test/cancel',
    );

    if ($scenario === 'active_trial') {
        expect($start)->toThrow(function (BillingException $failure): void {
            expect($failure->responseCode())->toBe('subscription_conflict');
        });
        $reader->assertCalled('forCustomer', fn ($call): bool => $call->arguments['customerId'] === 'cus_delayed_webhook');
        expect($gateway->calls('checkout'))->toBe([])
            ->and($account->fresh()->trial_consumed_at)->not->toBeNull();

        return;
    }

    $session = $start();
    $reader->assertCalled('forCustomer', fn ($call): bool => $call->arguments['customerId'] === 'cus_delayed_webhook');
    $gateway->assertCalled('checkout');
    $expectedTrialDays = $scenario === 'abandoned_checkout' ? 14 : 0;

    expect($session['id'])->toBe('cs_second_attempt')
        ->and($gateway->calls('checkout')[0]->arguments['trialDays'])->toBe($expectedTrialDays)
        ->and($account->fresh()->trial_consumed_at !== null)->toBe($scenario === 'canceled_trial');
})->with(['active_trial', 'canceled_trial', 'abandoned_checkout']);

it('invalidates a pending trial checkout when a delayed deletion webhook consumes the trial', function (): void {
    config()->set('nvl-billing.prices', ['pro' => ['monthly' => 'price_pro_month']]);
    config()->set('nvl-billing.trial.days', 14);
    app()->instance(BillingManagementAccess::class, new class implements BillingManagementAccess
    {
        public function assertCanManage(Authenticatable $actor, string $owner): void {}
    });

    $owner = billingOwnerId(7);
    $account = BillingAccount::query()->forceCreate([
        'tenant_id' => $owner,
        'email' => 'billing@example.test',
        'stripe_id' => 'cus_out_of_order_trial',
        'pending_checkout_attempt_id' => '22222222-2222-4222-8222-222222222222',
        'pending_checkout_price' => 'price_pro_month',
        'pending_checkout_expires_at' => CarbonImmutable::now()->addHour(),
        'pending_checkout_trial_days' => 14,
    ]);

    $canceledTrial = [
        'id' => 'sub_out_of_order_trial',
        'customer' => 'cus_out_of_order_trial',
        'status' => 'canceled',
        'ended_at' => now()->subMinute()->timestamp,
        'trial_start' => now()->subMinutes(10)->timestamp,
        'trial_end' => now()->addDays(14)->timestamp,
        'metadata' => ['type' => 'default'],
        'items' => ['data' => [['id' => 'si_out_of_order', 'price' => ['id' => 'price_pro_month', 'product' => 'prod_pro'], 'quantity' => 1]]],
    ];

    $reader = FakeSubscriptionReader::fake(app())
        ->willReturn('forCustomer', [$canceledTrial])
        ->willReturn('forCustomer', [$canceledTrial]);
    $payload = json_encode(['id' => 'evt_deleted_trial', 'type' => 'customer.subscription.deleted', 'created' => time(), 'data' => ['object' => $canceledTrial]], JSON_THROW_ON_ERROR);
    $timestamp = time();
    $signature = hash_hmac('sha256', "{$timestamp}.{$payload}", 'whsec_billing_test');
    app(BillingWebhooks::class)->process($payload, "t={$timestamp},v1={$signature}");

    expect($account->fresh()->trial_consumed_at)->not->toBeNull()
        ->and($account->fresh()->pending_checkout_attempt_id)->toBeNull();

    $gateway = FakeBillingGateway::fake(app())->willReturn('checkout', [
        'id' => 'cs_no_second_trial',
        'url' => 'https://checkout.stripe.test/no-second-trial',
        'expiresAt' => CarbonImmutable::now()->addHours(2),
    ]);

    $session = app(BillingCheckout::class)->start(
        $owner,
        billingActor(),
        'billing@example.test',
        'pro',
        'monthly',
        'https://app.test/success',
        'https://app.test/cancel',
    );

    expect($session['id'])->toBe('cs_no_second_trial')
        ->and($gateway->calls('checkout')[0]->arguments['trialDays'])->toBe(0);
    $reader->assertCalled('forCustomer', times: 2);
});

it('does not grant a second trial when a historical local subscription already carried a trial', function (): void {
    config()->set('nvl-billing.prices', ['pro' => ['monthly' => 'price_pro_month']]);
    config()->set('nvl-billing.trial.days', 14);
    app()->instance(BillingManagementAccess::class, new class implements BillingManagementAccess
    {
        public function assertCanManage(Authenticatable $actor, string $owner): void {}
    });

    $owner = billingOwnerId(7);
    $account = BillingAccount::query()->forceCreate(['tenant_id' => $owner, 'email' => 'billing@example.test', 'trial_consumed_at' => null]);
    BillingSubscription::factory()->forAccount($account)->create([
        'type' => 'default',
        'stripe_id' => 'sub_historical_trial',
        'stripe_status' => 'canceled',
        'trial_ends_at' => now()->subDays(10),
        'ends_at' => now()->subDays(5),
    ]);

    $gateway = FakeBillingGateway::fake(app())->willReturn('checkout', [
        'id' => 'cs_historical_no_trial',
        'url' => 'https://checkout.stripe.test/historical-no-trial',
        'expiresAt' => CarbonImmutable::now()->addHours(2),
    ]);

    $session = app(BillingCheckout::class)->start(
        $owner,
        billingActor(),
        'billing@example.test',
        'pro',
        'monthly',
        'https://app.test/success',
        'https://app.test/cancel',
    );

    expect($session['id'])->toBe('cs_historical_no_trial')
        ->and($gateway->calls('checkout')[0]->arguments['trialDays'])->toBe(0)
        ->and($account->fresh()->trial_consumed_at)->not->toBeNull();
});

it('updates and synchronizes a changed billing email on an existing account during checkout', function (string $accountState): void {
    config()->set('nvl-billing.prices', ['pro' => ['monthly' => 'price_pro_month']]);
    app()->instance(BillingManagementAccess::class, new class implements BillingManagementAccess
    {
        public function assertCanManage(Authenticatable $actor, string $owner): void {}
    });

    $events = [];
    app('events')->listen(BillingAccountChanged::class, function (BillingAccountChanged $event) use (&$events): void {
        $events[] = $event->operation;
    });

    $owner = billingOwnerId(7);
    $attributes = match ($accountState) {
        'local_only' => ['tenant_id' => $owner, 'name' => 'Acme Billing', 'email' => 'old@example.test', 'stripe_id' => null],
        'live_named' => ['tenant_id' => $owner, 'name' => 'Acme Billing', 'email' => 'old@example.test', 'stripe_id' => 'cus_live_named'],
        'live_unnamed' => ['tenant_id' => $owner, 'name' => null, 'email' => 'old@example.test', 'stripe_id' => 'cus_live_unnamed'],
        'deleted_customer' => ['tenant_id' => $owner, 'name' => 'Acme Billing', 'email' => 'old@example.test', 'stripe_id' => 'cus_deleted_email', 'provider_deleted_at' => now()],
    };
    $account = BillingAccount::query()->forceCreate($attributes);

    $reader = FakeSubscriptionReader::fake(app());
    $gateway = FakeBillingGateway::fake(app());
    if (str_starts_with($accountState, 'live_')) {
        $reader->willReturn('forCustomer', []);
        $gateway->willReturn('updateCustomer', null);
    }
    $gateway->willReturn('checkout', [
        'id' => 'cs_updated_email',
        'url' => 'https://checkout.stripe.test/updated-email',
        'expiresAt' => CarbonImmutable::now()->addHours(2),
    ]);

    $session = app(BillingCheckout::class)->start(
        $owner,
        billingActor(),
        '  new@example.test  ',
        'pro',
        'monthly',
        'https://app.test/success',
        'https://app.test/cancel',
    );

    expect($session['id'])->toBe('cs_updated_email')
        ->and($account->fresh()->email)->toBe('new@example.test')
        ->and($account->fresh()->name)->toBe($attributes['name'])
        ->and($gateway->calls('checkout')[0]->arguments['account']->email)->toBe('new@example.test')
        ->and($events)->toBe(['contact_updated']);

    if (str_starts_with($accountState, 'live_')) {
        $gateway->assertCalled('updateCustomer', fn ($call): bool => $call->arguments['name'] === ($attributes['name'] ?? '')
            && $call->arguments['email'] === 'new@example.test');
        $reader->assertCalled('forCustomer');
    } else {
        expect($gateway->calls('updateCustomer'))->toBe([])
            ->and($reader->calls('forCustomer'))->toBe([]);
    }
})->with(['local_only', 'live_named', 'live_unnamed', 'deleted_customer']);

it('does not change an existing account email or call Stripe when checkout is blocked by a subscription conflict', function (): void {
    config()->set('nvl-billing.prices', ['pro' => ['monthly' => 'price_pro_month']]);
    app()->instance(BillingManagementAccess::class, new class implements BillingManagementAccess
    {
        public function assertCanManage(Authenticatable $actor, string $owner): void {}
    });

    $owner = billingOwnerId(7);
    $account = BillingAccount::query()->forceCreate(['tenant_id' => $owner, 'name' => 'Acme', 'email' => 'old@example.test', 'stripe_id' => 'cus_blocked_email']);
    FakeSubscriptionReader::fake(app())->willReturn('forCustomer', [[
        'id' => 'sub_existing_remote',
        'customer' => 'cus_blocked_email',
        'status' => 'active',
        'metadata' => ['type' => 'default'],
        'items' => ['data' => [['id' => 'si_existing_remote', 'price' => ['id' => 'price_pro_month', 'product' => 'prod_pro'], 'quantity' => 1]]],
    ]]);
    $gateway = FakeBillingGateway::fake(app());

    expect(fn (): array => app(BillingCheckout::class)->start(
        $owner,
        billingActor(),
        'new@example.test',
        'pro',
        'monthly',
        'https://app.test/success',
        'https://app.test/cancel',
    ))->toThrow(function (BillingException $failure): void {
        expect($failure->responseCode())->toBe('subscription_conflict');
    });

    expect($account->fresh()->email)->toBe('old@example.test')
        ->and($gateway->calls('updateCustomer'))->toBe([])
        ->and($gateway->calls('checkout'))->toBe([]);
});

it('refuses a billing portal URL for a provider-deleted Stripe customer', function (): void {
    $owner = billingOwnerId(7);
    BillingAccount::query()->forceCreate([
        'tenant_id' => $owner,
        'email' => 'deleted@example.test',
        'stripe_id' => 'cus_deleted_portal',
        'provider_deleted_at' => now(),
    ]);
    app()->instance(BillingManagementAccess::class, new class implements BillingManagementAccess
    {
        public function assertCanManage(Authenticatable $actor, string $owner): void {}
    });
    $gateway = FakeBillingGateway::fake(app());

    expect(fn (): string => app(BillingPortal::class)->url($owner, billingActor(), 'https://app.test/billing'))
        ->toThrow(function (BillingException $failure): void {
            expect($failure->responseCode())->toBe('subscription_conflict');
        });
    expect($gateway->calls('portal'))->toBe([]);
});

it('matches configured return hosts case-insensitively for checkout and portal', function (): void {
    config()->set('nvl-billing.prices', ['pro' => ['monthly' => 'price_pro_month']]);
    config()->set('nvl-billing.checkout.return_hosts', ['App.Test']);
    app()->instance(BillingManagementAccess::class, new class implements BillingManagementAccess
    {
        public function assertCanManage(Authenticatable $actor, string $owner): void {}
    });

    $owner = billingOwnerId(7);
    $actor = billingActor();
    BillingAccount::query()->forceCreate(['tenant_id' => $owner, 'email' => 'billing@example.test', 'stripe_id' => 'cus_mixed_host']);
    FakeSubscriptionReader::fake(app())->willReturn('forCustomer', []);
    FakeBillingGateway::fake(app())
        ->willReturn('checkout', ['id' => 'cs_mixed_host', 'url' => 'https://checkout.stripe.test/mixed', 'expiresAt' => CarbonImmutable::now()->addHours(2)])
        ->willReturn('portal', 'https://billing.stripe.test/portal-mixed');

    $session = app(BillingCheckout::class)->start($owner, $actor, 'billing@example.test', 'pro', 'monthly', 'https://app.test/success', 'https://APP.TEST/cancel');
    $portalUrl = app(BillingPortal::class)->url($owner, $actor, 'https://app.test/billing');

    expect($session['id'])->toBe('cs_mixed_host')
        ->and($portalUrl)->toBe('https://billing.stripe.test/portal-mixed');
});

it('caps concurrent checkout preparation retries instead of looping indefinitely', function (): void {
    config()->set('nvl-billing.prices', ['pro' => ['monthly' => 'price_pro_month']]);
    app()->instance(BillingManagementAccess::class, new class implements BillingManagementAccess
    {
        public function assertCanManage(Authenticatable $actor, string $owner): void {}
    });

    $owner = billingOwnerId(7);
    $account = BillingAccount::query()->forceCreate(['tenant_id' => $owner, 'name' => 'Initial', 'email' => 'old@example.test', 'stripe_id' => 'cus_loop_checkout']);
    FakeSubscriptionReader::fake(app())->willReturn('forCustomer', []);

    $gateway = new class($account) implements BillingGateway
    {
        public int $updates = 0;

        public function __construct(private BillingAccount $account) {}

        public function checkout(BillingAccount $account, string $price, int $trialDays, string $successUrl, string $cancelUrl, CarbonImmutable $expiresAt, string $attemptId): array
        {
            throw new LogicException('Checkout should not be called.');
        }

        public function portal(BillingAccount $account, string $returnUrl): string
        {
            throw new LogicException('Portal should not be called.');
        }

        public function updateCustomer(BillingAccount $account, string $name, string $email): void
        {
            $this->updates++;
            BillingAccount::query()->whereKey($this->account->id)->update(['name' => 'Concurrent '.$this->updates]);
        }
    };
    app()->instance(BillingGateway::class, $gateway);

    expect(fn (): array => app(BillingCheckout::class)->start(
        $owner,
        billingActor(),
        'new@example.test',
        'pro',
        'monthly',
        'https://app.test/success',
        'https://app.test/cancel',
    ))->toThrow(function (BillingException $exception): void {
        expect($exception->responseCode())->toBe('reconciliation_required');
    });
    expect($gateway->updates)->toBe(4);
});
