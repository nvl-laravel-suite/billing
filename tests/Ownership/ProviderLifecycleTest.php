<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Nvl\Billing\Contracts\BillingManagementAccess;
use Nvl\Billing\Contracts\SubscriptionReader;
use Nvl\Billing\Models\BillingAccount;
use Nvl\Billing\Ownership\BillingCustomerIdentityConstraint;
use Nvl\Billing\Services\BillingAccess;
use Nvl\Billing\Services\BillingCheckout;
use Nvl\Billing\Services\BillingDoctor;
use Nvl\Billing\Services\BillingSubscriptionSyncer;
use Nvl\Billing\Tests\OwnerScopeTestCase;
use Nvl\Ownership\Contracts\OwnerSystemAccess;
use Nvl\Ownership\Services\OwnershipRunner;
use Nvl\Ownership\Tests\Fixtures\Actor;
use Nvl\Ownership\Tests\Fixtures\Company;
use Nvl\Support\Ownership\Contracts\OwnershipContext;
use Nvl\Support\Ownership\Services\OwnershipConstraintInspector;
use Nvl\Support\Ownership\ValueObjects\OwnerReference;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;

uses(OwnerScopeTestCase::class);

afterEach(function (): void {
    ApiRequestor::setHttpClient(null);
});

it('revokes access on provider deletion while preserving the immutable historical customer identity', function (): void {
    config(['nvl-ownership.system_operations' => ['billing.provider-callback']]);
    app()->bind(OwnerSystemAccess::class, fn () => new class implements OwnerSystemAccess
    {
        public function assertCanRun(string $operation, Model $owner): void {}
    });
    app(OwnershipRunner::class)->run(Company::query()->findOrFail(7), Actor::query()->findOrFail(1), function (): void {
        BillingAccount::query()->forceCreate(['email' => 'billing@example.test', 'stripe_id' => 'cus_deleted']);
        app(BillingSubscriptionSyncer::class)->sync(['id' => 'sub_deleted', 'customer' => 'cus_deleted', 'status' => 'active',
            'items' => ['data' => [['id' => 'si_deleted', 'price' => ['id' => 'price_pro', 'product' => 'prod_native'], 'quantity' => 1]]]]);
        expect(app(BillingAccess::class)->forOwner(app(OwnershipContext::class)->requireOwner())['features'])->toContain('reports');
    });
    $body = json_encode(['id' => 'evt_delete', 'type' => 'customer.deleted', 'data' => ['object' => ['id' => 'cus_deleted']]], JSON_THROW_ON_ERROR);
    $stamp = time();
    $signature = hash_hmac('sha256', $stamp.'.'.$body, 'whsec_billing_test');
    foreach ([1, 2] as $replay) {
        $this->call('POST', '/nvl/billing/stripe/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_Stripe_Signature' => 't='.$stamp.',v1='.$signature], $body)->assertSuccessful();
    }
    app(OwnershipRunner::class)->run(Company::query()->findOrFail(7), Actor::query()->findOrFail(1), function (): void {
        expect(BillingAccount::query()->sole()->stripe_id)->toBe('cus_deleted')
            ->and(BillingAccount::query()->sole()->provider_deleted_at)->not->toBeNull()
            ->and(app(BillingAccess::class)->forOwner(app(OwnershipContext::class)->requireOwner())['features'])->not->toContain('reports');
    });
});

it('allows a provider-deleted customer to subscribe again with a replacement Stripe customer while preserving trial consumption and active immutability', function (): void {
    config([
        'nvl-ownership.system_operations' => ['billing.provider-callback'],
        'nvl-billing.trial.days' => 14,
    ]);
    app()->bind(OwnerSystemAccess::class, fn () => new class implements OwnerSystemAccess
    {
        public function assertCanRun(string $operation, Model $owner): void {}
    });
    app()->bind(BillingManagementAccess::class, fn () => new class implements BillingManagementAccess
    {
        public function assertCanManage(Authenticatable $actor, OwnerReference $owner): void {}
    });

    app(OwnershipRunner::class)->run(Company::query()->findOrFail(7), Actor::query()->findOrFail(1), function (): void {
        BillingAccount::query()->forceCreate([
            'name' => 'Acme',
            'email' => 'old@example.test',
            'stripe_id' => 'cus_deleted_before_resub',
            'trial_consumed_at' => CarbonImmutable::now()->subMonth(),
        ]);
    });

    $deleteBody = json_encode(['id' => 'evt_delete_resub', 'type' => 'customer.deleted', 'data' => ['object' => ['id' => 'cus_deleted_before_resub']]], JSON_THROW_ON_ERROR);
    $stamp = time();
    $deleteSignature = hash_hmac('sha256', $stamp.'.'.$deleteBody, 'whsec_billing_test');
    $this->call('POST', '/nvl/billing/stripe/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_Stripe_Signature' => 't='.$stamp.',v1='.$deleteSignature], $deleteBody)->assertSuccessful();

    $requests = [];
    $responses = [
        ['object' => 'customer', 'id' => 'cus_replacement_live'],
        ['object' => 'checkout.session', 'id' => 'cs_replacement_live', 'url' => 'https://checkout.stripe.test/replacement-live'],
    ];
    $http = Mockery::mock(ClientInterface::class);
    $http->shouldReceive('request')->twice()->andReturnUsing(function (string $method, string $url, array $headers, array $parameters) use (&$requests, &$responses): array {
        $requests[] = compact('method', 'url', 'headers', 'parameters');

        return [json_encode(array_shift($responses), JSON_THROW_ON_ERROR), 200, ['Request-Id' => 'req_resub']];
    });
    ApiRequestor::setHttpClient($http);

    app(OwnershipRunner::class)->run(Company::query()->findOrFail(7), Actor::query()->findOrFail(1), function () use (&$requests): void {
        $owner = app(OwnershipContext::class)->requireOwner();
        $account = BillingAccount::query()->sole();

        expect(fn () => DB::table($account->getTable())->where('id', $account->id)->update(['provider_deleted_at' => null]))
            ->toThrow(QueryException::class);

        $session = app(BillingCheckout::class)->start(
            $owner,
            Actor::query()->findOrFail(1),
            'new@example.test',
            'pro',
            'monthly',
            'https://example.test/success',
            'https://example.test/cancel',
        );

        $fresh = $account->fresh();
        expect($session['id'])->toBe('cs_replacement_live')
            ->and($fresh->stripe_id)->toBe('cus_replacement_live')
            ->and($fresh->provider_deleted_at)->toBeNull()
            ->and($fresh->email)->toBe('new@example.test')
            ->and($fresh->trial_consumed_at)->not->toBeNull()
            ->and($requests[0]['parameters'])->toBe(['name' => 'Acme', 'email' => 'new@example.test'])
            ->and($requests[1]['parameters']['customer'])->toBe('cus_replacement_live')
            ->and(array_key_exists('trial_end', $requests[1]['parameters']['subscription_data']))->toBeFalse();

        expect(fn () => DB::table($fresh->getTable())->where('id', $fresh->id)->update(['stripe_id' => 'cus_hijack']))
            ->toThrow(QueryException::class);
    });

    $newSub = [
        'id' => 'sub_replacement_live',
        'customer' => 'cus_replacement_live',
        'status' => 'active',
        'metadata' => ['type' => 'default'],
        'items' => ['data' => [['id' => 'si_replacement_live', 'price' => ['id' => 'price_pro', 'product' => 'prod_native'], 'quantity' => 1]]],
    ];
    $reader = Mockery::mock(SubscriptionReader::class);
    $reader->shouldReceive('forCustomer')->once()->with('cus_replacement_live')->andReturn([$newSub]);
    app()->instance(SubscriptionReader::class, $reader);

    $createdBody = json_encode(['id' => 'evt_sub_replacement', 'type' => 'customer.subscription.created', 'data' => ['object' => $newSub]], JSON_THROW_ON_ERROR);
    $createdSignature = hash_hmac('sha256', $stamp.'.'.$createdBody, 'whsec_billing_test');
    $this->call('POST', '/nvl/billing/stripe/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_Stripe_Signature' => 't='.$stamp.',v1='.$createdSignature], $createdBody)->assertSuccessful();

    $staleDeletedBody = json_encode(['id' => 'evt_old_customer_late', 'type' => 'customer.deleted', 'data' => ['object' => ['id' => 'cus_deleted_before_resub']]], JSON_THROW_ON_ERROR);
    $staleDeletedSignature = hash_hmac('sha256', $stamp.'.'.$staleDeletedBody, 'whsec_billing_test');
    $this->call('POST', '/nvl/billing/stripe/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_Stripe_Signature' => 't='.$stamp.',v1='.$staleDeletedSignature], $staleDeletedBody)->assertSuccessful();

    app(OwnershipRunner::class)->run(Company::query()->findOrFail(7), Actor::query()->findOrFail(1), function (): void {
        expect(app(BillingAccess::class)->forOwner(app(OwnershipContext::class)->requireOwner())['features'])->toContain('reports')
            ->and(BillingAccount::query()->sole()->stripe_id)->toBe('cus_replacement_live')
            ->and(BillingAccount::query()->sole()->provider_deleted_at)->toBeNull();
    });
});

it('upgrades and rolls back the adopted customer identity trigger via the forward migration', function (): void {
    $migration = require __DIR__.'/../../database/migrations/billing/2026_12_07_090000_nvl_billing_allow_deleted_customer_replacement.php';
    $model = new BillingAccount;
    $constraint = new BillingCustomerIdentityConstraint(new OwnershipConstraintInspector);

    expect(app(BillingDoctor::class)->inspect()['checks']['ownership_adoption'])->toBeTrue();

    $migration->down();
    expect($constraint->hasTrigger($model->getConnection(), $model->getTable(), BillingCustomerIdentityConstraint::legacyPurpose()))->toBeTrue()
        ->and($constraint->hasTrigger($model->getConnection(), $model->getTable(), BillingCustomerIdentityConstraint::activePurpose()))->toBeFalse()
        ->and(app(BillingDoctor::class)->inspect()['checks']['ownership_adoption'])->toBeFalse();

    $migration->up();
    $migration->up();
    expect($constraint->hasTrigger($model->getConnection(), $model->getTable(), BillingCustomerIdentityConstraint::activePurpose()))->toBeTrue()
        ->and($constraint->hasTrigger($model->getConnection(), $model->getTable(), BillingCustomerIdentityConstraint::legacyPurpose()))->toBeFalse()
        ->and(app(BillingDoctor::class)->inspect()['checks']['ownership_adoption'])->toBeTrue();
});
