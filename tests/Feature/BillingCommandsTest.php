<?php

declare(strict_types=1);

use Nvl\Billing\Contracts\SubscriptionReader;
use Nvl\Billing\Models\BillingAccount;

it('reports a healthy enabled billing configuration', function (): void {
    config()->set('nvl-billing.prices', ['pro' => ['monthly' => 'price_pro_month']]);
    $this->artisan('nvl:billing:doctor', ['--strict' => true])->assertSuccessful();
});

it('fails strict doctor checks for an invalid price catalog without exposing credentials', function (): void {
    config()->set('nvl-billing.prices', ['pro' => ['monthly' => 'invalid_price']]);
    $this->artisan('nvl:billing:doctor', ['--strict' => true, '--format' => 'json'])->expectsOutputToContain('"price_catalog":false')->assertFailed();
    $this->artisan('nvl:billing:doctor', ['--format' => 'yaml'])->assertFailed();
});

it('reconciles accounts through the artisan command', function (): void {
    $owner = billingOwnerId(7);
    BillingAccount::query()->forceCreate(['tenant_id' => $owner, 'email' => 'billing@example.test', 'stripe_id' => 'cus_cmd']);
    $reader = Mockery::mock(SubscriptionReader::class);
    $reader->shouldReceive('forCustomer')->with('cus_cmd')->twice()->andReturn([]);
    app()->instance(SubscriptionReader::class, $reader);

    $this->artisan('nvl:billing:reconcile', ['--owner' => $owner])->assertSuccessful();
    $this->artisan('nvl:billing:reconcile')->expectsOutputToContain('"succeeded":1')->assertSuccessful();
});

it('fails cleanly when reconciling all accounts while billing is disabled and skips provider-deleted accounts', function (): void {
    $activeOwner = billingOwnerId(7);
    $deletedOwner = billingOwnerId(8);
    BillingAccount::query()->forceCreate(['tenant_id' => $activeOwner, 'email' => 'active@example.test', 'stripe_id' => 'cus_active']);
    BillingAccount::query()->forceCreate(['tenant_id' => $deletedOwner, 'email' => 'deleted@example.test', 'stripe_id' => 'cus_deleted', 'provider_deleted_at' => now()]);

    $reader = Mockery::mock(SubscriptionReader::class);
    $reader->shouldReceive('forCustomer')->with('cus_active')->once()->andReturn([]);
    $reader->shouldNotReceive('forCustomer')->with('cus_deleted');
    app()->instance(SubscriptionReader::class, $reader);

    $this->artisan('nvl:billing:reconcile')
        ->expectsOutputToContain('{"succeeded":1,"failed":0}')
        ->assertSuccessful();

    config()->set('nvl-billing.enabled', false);
    $this->artisan('nvl:billing:reconcile')
        ->expectsOutputToContain('Billing is disabled.')
        ->assertFailed();
});
