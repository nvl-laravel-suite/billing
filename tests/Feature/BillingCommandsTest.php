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
