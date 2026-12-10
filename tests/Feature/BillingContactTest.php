<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Nvl\Billing\Contracts\BillingGateway;
use Nvl\Billing\Contracts\BillingManagementAccess;
use Nvl\Billing\Exceptions\BillingException;
use Nvl\Billing\Models\BillingAccount;
use Nvl\Billing\Services\BillingContacts;
use Nvl\Billing\Testing\FakeBillingGateway;

it('updates only an authorized tenant billing contact and synchronizes Stripe', function (): void {
    $tenantId = billingOwnerId(7);
    $account = BillingAccount::query()->forceCreate(['tenant_id' => $tenantId, 'email' => 'old@example.test', 'stripe_id' => 'cus_test']);
    app()->instance(BillingManagementAccess::class, new class implements BillingManagementAccess
    {
        public function assertCanManage(Authenticatable $actor, string $owner): void {}
    });
    $gateway = new class implements BillingGateway
    {
        public int $updates = 0;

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
        }
    };
    app()->instance(BillingGateway::class, $gateway);
    $updated = app(BillingContacts::class)->update($tenantId, billingActor(), 'Acme Billing', 'billing@example.test');
    expect($updated->id)->toBe($account->id)->and($account->fresh()->name)->toBe('Acme Billing')->and($account->fresh()->email)->toBe('billing@example.test')->and($gateway->updates)->toBe(1);
});

it('creates a contact locally before the tenant has a Stripe customer', function (): void {
    $tenantId = billingOwnerId(7);
    app()->instance(BillingManagementAccess::class, new class implements BillingManagementAccess
    {
        public function assertCanManage(Authenticatable $actor, string $owner): void {}
    });
    $contact = app(BillingContacts::class)->update($tenantId, billingActor(), '  Accounts Team  ', '  accounts@example.test  ');
    expect($contact->tenant_id)->toBe($tenantId)->and($contact->name)->toBe('Accounts Team')->and($contact->email)->toBe('accounts@example.test')->and($contact->stripe_id)->toBeNull();
});

it('rejects invalid billing contacts without creating an account', function (): void {
    app()->instance(BillingManagementAccess::class, new class implements BillingManagementAccess
    {
        public function assertCanManage(Authenticatable $actor, string $owner): void {}
    });
    expect(fn () => app(BillingContacts::class)->update(billingOwnerId(7), billingActor(), ' ', 'not-an-email'))->toThrow(InvalidArgumentException::class)->and(BillingAccount::query()->count())->toBe(0);
});

it('rejects remote contact updates inside an outer transaction without changing either side', function (): void {
    $owner = billingOwnerId(7);
    $account = BillingAccount::query()->forceCreate(['tenant_id' => $owner, 'name' => 'Original', 'email' => 'old@example.test', 'stripe_id' => 'cus_outer_contact']);
    $access = Mockery::mock(BillingManagementAccess::class);
    $access->shouldReceive('assertCanManage')->once();
    app()->instance(BillingManagementAccess::class, $access);
    $gateway = FakeBillingGateway::fake(app())->willReturn('updateCustomer', null);
    $connection = $account->getConnection();
    $actor = billingActor();
    $connection->beginTransaction();
    try {
        expect(fn () => app(BillingContacts::class)->update($owner, $actor, 'Changed', 'changed@example.test'))
            ->toThrow(DomainException::class, 'outside a database transaction');
        expect($gateway->calls('updateCustomer'))->toBe([])
            ->and($account->fresh()->name)->toBe('Original')
            ->and($account->fresh()->email)->toBe('old@example.test');
    } finally {
        $connection->rollBack();
    }
});

it('synchronizes Stripe when a customer ID is concurrently attached before the contact lock', function (): void {
    $owner = billingOwnerId(7);
    $actor = billingActor();
    $account = BillingAccount::query()->forceCreate(['tenant_id' => $owner, 'email' => 'old@example.test', 'stripe_id' => null]);

    app()->instance(BillingManagementAccess::class, new class implements BillingManagementAccess
    {
        public function assertCanManage(Authenticatable $actor, string $owner): void {}
    });

    $attached = false;
    BillingAccount::retrieved(function (BillingAccount $retrieved) use ($account, &$attached): void {
        if (! $attached && $retrieved->id === $account->id && $retrieved->stripe_id === null) {
            $attached = true;
            BillingAccount::query()->whereKey($account->id)->update(['stripe_id' => 'cus_concurrent']);
        }
    });

    try {
        $gateway = FakeBillingGateway::fake(app())->willReturn('updateCustomer', null);
        $updated = app(BillingContacts::class)->update($owner, $actor, 'Synced Name', 'synced@example.test');

        expect($updated->stripe_id)->toBe('cus_concurrent')
            ->and($account->fresh()->name)->toBe('Synced Name')
            ->and($account->fresh()->email)->toBe('synced@example.test')
            ->and($gateway->calls('updateCustomer'))->toHaveCount(1);
    } finally {
        BillingAccount::flushEventListeners();
        BillingAccount::boot();
    }
});

it('repeats provider synchronization when another contact update commits during the provider call', function (): void {
    $owner = billingOwnerId(7);
    $actor = billingActor();
    $account = BillingAccount::query()->forceCreate(['tenant_id' => $owner, 'name' => 'Original', 'email' => 'old@example.test', 'stripe_id' => 'cus_interleaved_contact']);
    app()->instance(BillingManagementAccess::class, new class implements BillingManagementAccess
    {
        public function assertCanManage(Authenticatable $actor, string $owner): void {}
    });
    $gateway = new class implements BillingGateway
    {
        /** @var list<string> */
        public array $remote = [];

        public ?Closure $competitor = null;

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
            $this->remote[] = $name;
            $competitor = $this->competitor;
            $this->competitor = null;
            if ($competitor !== null) {
                $competitor();
            }
        }
    };
    $gateway->competitor = static fn () => app(BillingContacts::class)->update($owner, $actor, 'Second', 'second@example.test');
    app()->instance(BillingGateway::class, $gateway);

    app(BillingContacts::class)->update($owner, $actor, 'First', 'first@example.test');

    expect($gateway->remote)->toBe(['First', 'Second', 'First'])
        ->and($account->fresh()->name)->toBe('First')
        ->and($account->fresh()->email)->toBe('first@example.test');
});

it('updates a provider-deleted billing account contact locally without calling Stripe', function (): void {
    $owner = billingOwnerId(7);
    $actor = billingActor();
    $account = BillingAccount::query()->forceCreate([
        'tenant_id' => $owner,
        'name' => 'Old Name',
        'email' => 'old@example.test',
        'stripe_id' => 'cus_deleted_contact',
        'provider_deleted_at' => now(),
    ]);
    app()->instance(BillingManagementAccess::class, new class implements BillingManagementAccess
    {
        public function assertCanManage(Authenticatable $actor, string $owner): void {}
    });
    $gateway = FakeBillingGateway::fake(app());

    $updated = app(BillingContacts::class)->update($owner, $actor, 'New Name', 'new@example.test');

    expect($updated->id)->toBe($account->id)
        ->and($account->fresh()->name)->toBe('New Name')
        ->and($account->fresh()->email)->toBe('new@example.test')
        ->and($account->fresh()->provider_deleted_at)->not->toBeNull()
        ->and($gateway->calls('updateCustomer'))->toBe([]);
});

it('caps concurrent contact synchronization retries instead of looping indefinitely', function (): void {
    $owner = billingOwnerId(7);
    $actor = billingActor();
    $account = BillingAccount::query()->forceCreate(['tenant_id' => $owner, 'name' => 'Original', 'email' => 'old@example.test', 'stripe_id' => 'cus_loop_contact']);
    app()->instance(BillingManagementAccess::class, new class implements BillingManagementAccess
    {
        public function assertCanManage(Authenticatable $actor, string $owner): void {}
    });

    $gateway = new class($account) implements BillingGateway
    {
        public int $calls = 0;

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
            $this->calls++;
            BillingAccount::query()->whereKey($this->account->id)->update(['name' => 'Concurrent '.$this->calls]);
        }
    };
    app()->instance(BillingGateway::class, $gateway);

    expect(fn (): BillingAccount => app(BillingContacts::class)->update($owner, $actor, 'Target', 'target@example.test'))
        ->toThrow(function (BillingException $exception): void {
            expect($exception->responseCode())->toBe('reconciliation_required');
        });
    expect($gateway->calls)->toBe(3);
});
