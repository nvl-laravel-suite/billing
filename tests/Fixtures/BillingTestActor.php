<?php

declare(strict_types=1);

namespace Nvl\Billing\Tests\Fixtures;

use Illuminate\Foundation\Auth\User;

/**
 * Persisted test actor for Billing authorization and freshness scenarios.
 *
 * @property int $id
 * @property string $name
 * @property string $email
 */
final class BillingTestActor extends User
{
    protected $table = 'billing_test_actors';

    /** @var list<string> */
    protected $fillable = ['name', 'email'];
}
