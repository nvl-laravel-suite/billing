<?php

declare(strict_types=1);

namespace Nvl\Billing\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use JsonException;
use Nvl\Billing\Providers\BillingServiceProvider;
use Nvl\Billing\Services\BillingWebhooks;
use Nvl\Billing\Tests\Fixtures\BillingTestActor;
use Nvl\Support\Providers\SupportServiceProvider;
use Orchestra\Testbench\TestCase;
use Stripe\Exception\SignatureVerificationException;
use UnexpectedValueException;

/** Installs Billing migrations, configuration, and consumer webhook test route. */
abstract class BillingTestCase extends TestCase
{
    /** @return list<class-string> */
    protected function getPackageProviders($app): array
    {
        return [
            SupportServiceProvider::class,
            BillingServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set([
            'nvl-billing.enabled' => true,
            'nvl-billing.checkout.return_hosts' => ['app.test', 'example.test'],
            'nvl-billing.migrations.enabled' => false,
            'nvl-billing.adoption.cashier_models' => true,
            'cashier.webhook.secret' => 'whsec_billing_test',
            'cashier.secret' => 'sk_test_billing',
            'nvl-billing.prices' => ['pro' => ['monthly' => 'price_pro']],
            'nvl-billing.access.plans.pro' => ['features' => ['reports'], 'limits' => ['seats' => 10]],
        ]);
    }

    /** Consumer-owned webhook transport; domain verification remains in BillingWebhooks. */
    protected function defineRoutes($router): void
    {
        $router->post('/nvl/billing/stripe/webhook', function (Request $request) {
            try {
                app(BillingWebhooks::class)->process($request->getContent(), (string) $request->header('Stripe-Signature', ''));
            } catch (SignatureVerificationException) {
                abort(403);
            } catch (InvalidArgumentException|JsonException|UnexpectedValueException) {
                abort(400);
            }

            return response()->noContent();
        })->name('nvl.billing.webhook');
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('billing_test_actors')) {
            Schema::create('billing_test_actors', function (Blueprint $table): void {
                $table->id();
                $table->string('name');
                $table->string('email');
                $table->timestamps();
            });
        }
        BillingTestActor::query()->firstOrCreate(['id' => 1], ['name' => 'Billing Admin', 'email' => 'admin@example.test']);

        foreach (glob(__DIR__.'/../database/migrations/billing/*.php') ?: [] as $path) {
            (require $path)->up();
        }
    }
}
