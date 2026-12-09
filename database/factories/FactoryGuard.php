<?php

declare(strict_types=1);

namespace Nvl\Billing\Database\Factories;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/** Checks actual persisted billing parents. @internal */
final readonly class FactoryGuard
{
    /** Validate a stable native scalar key. */
    public static function identifier(mixed $key): int|string
    {
        if ((! is_string($key) && ! is_int($key)) || $key === '') {
            throw new InvalidArgumentException('Billing fixture identifiers require a nonempty native scalar.');
        }

        return $key;
    }

    /** Require an existing parent on the same connection. */
    public static function parent(Model $parent, Model $child): void
    {
        if (! $parent->exists || $parent->getConnection() !== $child->getConnection()) {
            throw new InvalidArgumentException('Billing factories require their actual persisted parent source.');
        }
    }
}
