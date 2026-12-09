<?php

declare(strict_types=1);

use Nvl\Billing\Tests\BillingTestCase;
use Nvl\Billing\Tests\Fixtures\BillingTestActor;

require_once __DIR__.'/BillingTestCase.php';
uses(BillingTestCase::class)->in(__DIR__.'/Feature');

function billingOwnerId(int $key = 7): string
{
    return sprintf('00000000-0000-4000-8000-%012d', $key);
}

function billingActor(int $id = 1): BillingTestActor
{
    return BillingTestActor::query()->findOrFail($id);
}
