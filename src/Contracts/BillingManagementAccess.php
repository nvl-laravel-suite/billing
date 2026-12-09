<?php

declare(strict_types=1);

namespace Nvl\Billing\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Authorizes an actor to change one owner's billing relationship.
 *
 * @api
 */
interface BillingManagementAccess
{
    /** Assert that the actor may manage billing for the selected owner. */
    public function assertCanManage(Authenticatable $actor, string $owner): void;
}
