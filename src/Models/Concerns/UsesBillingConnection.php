<?php

declare(strict_types=1);

namespace Nvl\Billing\Models\Concerns;

use Nvl\Support\Config\PackageStorage;

/** Keeps billing records on the configured billing connection. */
trait UsesBillingConnection
{
    /** Resolve the explicit connection selected by Billing configuration. */
    public function getConnectionName(): ?string
    {
        return PackageStorage::connectionName($this->connection ?? PackageStorage::connection('billing') ?? parent::getConnectionName());
    }
}
