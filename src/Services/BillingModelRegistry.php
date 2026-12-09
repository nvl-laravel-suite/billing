<?php

declare(strict_types=1);

namespace Nvl\Billing\Services;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Nvl\Billing\Models\BillingAccount;
use Nvl\Billing\Models\BillingSubscription;
use Nvl\Support\Models\ConfiguredModelResolver;
use Nvl\Support\OwnerRegistry;
use ReflectionClass;
use ReflectionMethod;

/**
 * Freezes the configured financial roots while retaining native schema and source identity.
 *
 * @api
 */
final class BillingModelRegistry
{
    /** @var class-string<BillingAccount>|null */
    private ?string $accountClass = null;

    /** @var class-string<BillingSubscription>|null */
    private ?string $subscriptionClass = null;

    private bool $accountValidated = false;

    private bool $subscriptionValidated = false;

    /** Retain deployment configuration and the canonical native identity registry. */
    public function __construct(
        private readonly Repository $configuration,
        private readonly OwnerRegistry $identities,
    ) {}

    /** Freeze both root classes before compiling native resource and provider identities. @internal */
    public function prepare(): void
    {
        $this->prepareAccount();
        $this->prepareSubscription();
    }

    /** Resolve and validate the deployment's effective account model.
     * @return class-string<BillingAccount>
     */
    public function accountModel(): string
    {
        $class = $this->prepareAccount();
        if (! $this->accountValidated) {
            $this->assertCapabilities(new $class, new BillingAccount);
            $this->accountValidated = true;
        }

        return $class;
    }

    /** Resolve the configured root from native framework entry points.
     * @internal
     *
     * @return class-string<BillingAccount>
     */
    public static function accountClass(): string
    {
        return Container::getInstance()->make(self::class)->accountModel();
    }

    /** Construct the configured root on its package-owned source.
     * @internal
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function newAccount(array $attributes = []): BillingAccount
    {
        $class = self::accountClass();

        return new $class($attributes);
    }

    /** Build a canonical native root query.
     * @internal
     *
     * @return Builder<BillingAccount>
     */
    public static function accountQuery(): Builder
    {
        return self::newAccount()->newQuery();
    }

    /** Resolve and validate the deployment's effective subscription model.
     * @return class-string<BillingSubscription>
     */
    public function subscriptionModel(): string
    {
        $class = $this->prepareSubscription();
        if (! $this->subscriptionValidated) {
            $this->assertCapabilities(new $class, new BillingSubscription);
            $this->subscriptionValidated = true;
        }

        return $class;
    }

    /** Resolve the configured root from native framework entry points.
     * @internal
     *
     * @return class-string<BillingSubscription>
     */
    public static function subscriptionClass(): string
    {
        return Container::getInstance()->make(self::class)->subscriptionModel();
    }

    /** Construct the configured root on its package-owned source.
     * @internal
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function newSubscription(array $attributes = []): BillingSubscription
    {
        $class = self::subscriptionClass();

        return new $class($attributes);
    }

    /** Build a canonical native root query.
     * @internal
     *
     * @return Builder<BillingSubscription>
     */
    public static function subscriptionQuery(): Builder
    {
        return self::newSubscription()->newQuery();
    }

    /** @return class-string<BillingAccount> */
    private function prepareAccount(): string
    {
        if ($this->accountClass !== null) {
            return $this->accountClass;
        }

        return $this->accountClass = $this->resolveRoot('nvl-billing.models.account', BillingAccount::class, 'billing.accounts');
    }

    /** @return class-string<BillingSubscription> */
    private function prepareSubscription(): string
    {
        if ($this->subscriptionClass !== null) {
            return $this->subscriptionClass;
        }

        return $this->subscriptionClass = $this->resolveRoot('nvl-billing.models.subscription', BillingSubscription::class, 'billing.subscriptions');
    }

    /**
     * Resolve and register one configured concrete subclass.
     *
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $base
     * @return class-string<TModel>
     */
    private function resolveRoot(string $path, string $base, string $alias): string
    {
        $configured = $this->configuration->get($path, $base);
        if (! is_string($configured) || ! is_a($configured, Model::class, true) || ! is_a($configured, $base, true)
            || ! (new ReflectionClass($configured))->isInstantiable()) {
            throw new InvalidArgumentException('Configured models must be concrete subclasses of their advertised base.');
        }

        $class = (new ConfiguredModelResolver)->resolve($configured, $base);
        $this->identities->registerReplacement($alias, $base, $class);

        return $class;
    }

    /** Validate required casts, canonical query hooks, UUID identity, and storage source. */
    private function assertCapabilities(Model $configured, Model $base): void
    {
        foreach ($base->getCasts() as $attribute => $cast) {
            if (($configured->getCasts()[$attribute] ?? null) !== $cast) {
                throw new InvalidArgumentException('Configured models must retain required package casts.');
            }
        }
        foreach (['save', 'delete', 'newQueryForRestoration', 'newQuery', 'newModelQuery', 'registerGlobalScopes', 'newEloquentBuilder', 'newInstance', 'newFromBuilder', 'getConnection'] as $method) {
            if ((new ReflectionMethod($configured, $method))->getDeclaringClass()->getName() !== (new ReflectionMethod($base, $method))->getDeclaringClass()->getName()) {
                throw new InvalidArgumentException('Configured models must retain canonical query and persistence hooks.');
            }
        }
        if ($configured->getKeyName() !== $base->getKeyName() || $configured->getKeyType() !== 'string' || $configured->getIncrementing()) {
            throw new InvalidArgumentException('Configured models must retain native UUID identity.');
        }
        if ($configured->getConnection() !== $base->getConnection() || $configured->getTable() !== $base->getTable()
            || $configured->getForeignKey() !== $base->getForeignKey()) {
            throw new InvalidArgumentException('Configured financial roots must retain their package table, actual connection and native foreign key.');
        }
    }
}
