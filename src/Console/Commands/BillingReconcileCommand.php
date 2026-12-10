<?php

declare(strict_types=1);

namespace Nvl\Billing\Console\Commands;

use Exception;
use Illuminate\Console\Command;
use Nvl\Billing\Services\BillingModelRegistry;
use Nvl\Billing\Services\BillingReconciler;

/** Reconciles billing accounts from Stripe. */
final class BillingReconcileCommand extends Command
{
    protected $signature = 'nvl:billing:reconcile {--owner= : Billing owner identifier}';

    protected $description = 'Reconcile owner subscriptions from Stripe';

    /** Reconcile one selected owner or every account linked to a Stripe customer. */
    public function handle(BillingReconciler $reconciler): int
    {
        $selected = $this->option('owner');
        if (is_string($selected) && $selected !== '') {
            $reconciler->reconcile($selected);

            return self::SUCCESS;
        }
        if (config('nvl-billing.enabled') !== true) {
            $this->error('Billing is disabled.');

            return self::FAILURE;
        }
        $succeeded = 0;
        $failed = 0;
        foreach (BillingModelRegistry::accountQuery()->useWritePdo()->whereNotNull('stripe_id')->whereNull('provider_deleted_at')->orderBy('id')->lazyById(100) as $account) {
            try {
                $reconciler->reconcileAccount($account);
                $succeeded++;
            } catch (Exception) {
                $failed++;
            }
        }
        $this->line(json_encode(['succeeded' => $succeeded, 'failed' => $failed], JSON_THROW_ON_ERROR));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
