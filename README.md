# NVL Billing

Owner-scoped subscription billing for PHP 8.4 and Laravel 13. Cashier and Stripe remain required because Billing uses their subscription models and provider protocol.

Consumers own data objects, Actions, controllers, routes and response resources. Native services retain authorization, checkout idempotency, transactions, committed events, reconciliation and signed webhook replay handling.

## Required bindings

Bind `Nvl\Billing\Contracts\BillingManagementAccess` to host policy before calling management operations (`BillingCheckout`, `BillingContacts`, `BillingPortal`). Its default (`DenyBillingManagementAccess`) fails closed with `BindingRequiredException`. Native services reload canonical Eloquent actors before consulting host permissions; non-Eloquent identity freshness remains the host provider's responsibility. `BillingGateway` and `SubscriptionReader` remain replaceable Stripe provider adapter boundaries.

BillingAccount array/JSON serialization hides the Stripe customer identifier and pending Checkout URL, attempt identifier, session identifier and request hash by default. Native services retain direct attribute access. Project explicitly authorized response fields instead of exposing account models or making recovery metadata visible.

## Services

- `BillingCheckout::start(string $owner, Authenticatable $actor, string $billingEmail, string $plan, string $interval, string $successUrl, string $cancelUrl): array` returns `array{id:string,url:string,expiresAt:CarbonImmutable}`. Pending attempts and provider idempotency keys survive retries.
- `BillingContacts::update(string $owner, Authenticatable $actor, string $name, string $email): BillingAccount` synchronizes the contact through the configured gateway.
- `BillingAccess::forOwner(string $owner): array` returns `array{plan:?string,state:string,features:list<string>,limits:array<string,int>}` from synchronized subscription state.
- `BillingPortal::url(string $owner, Authenticatable $actor, string $returnUrl): string` creates an authorized provider portal URL.
- `BillingWebhooks::process(string $payload, string $signature): void` verifies the original bytes with Stripe's signature verifier, resolves the stored customer account, deduplicates receipts and refreshes subscription notifications through `SubscriptionReader` before applying current state transactionally.
- `BillingReconciler::reconcile(string $owner): void` refreshes one owner's synchronized Stripe subscriptions.

Owner-facing services require a valid UUID `$owner` identifier string and throw `InvalidArgumentException` otherwise.

`nvl:billing:reconcile` without `--owner` fails cleanly when Billing is disabled, skips provider-deleted accounts, and continues after an account's provider or operational failure. It emits JSON `succeeded`/`failed` counts and exits nonzero if any reconciliation failed; provider payloads and exception messages are omitted. An explicit `--owner` retains direct failure propagation.

Bind `BillingManagementAccess` to host policy before management operations. Native services reload canonical Eloquent actors before consulting host permissions; non-Eloquent identity freshness remains the host provider’s responsibility. Inject `BillingAccess` and `BillingPortal` directly; their duplicate workflow interfaces are removed. Historical provider identities remain intact.

Billing registers no HTTP routes. Consumer webhook endpoints pass raw request bytes and the Stripe signature header to `BillingWebhooks`; consumers map domain failures to HTTP responses. Consumer DTOs and resources project returned models and arrays.

Enable `nvl-billing.enabled`, configure prices, `nvl-billing.checkout.return_hosts` and the Stripe webhook secret, and choose one migration owner. Cashier model adoption and suppression of Cashier's own routes remain explicit configuration choices. Never load both published and automatic package migrations.

The account lifecycle migration makes `tenant_id` nullable and adds `provider_deleted_at`. In production its rollback refuses while accounts exist, so retiring populated storage requires an explicit reviewed migration; see the rollback notes below. All Billing migrations use `nvl-billing.connection` or the shared Core default, matching the models.

`BillingGateway` and `SubscriptionReader` are provider adapter boundaries. `FakeBillingGateway` accepts native session arrays for consumer tests. Billing stays separately installed; applications that do not need subscriptions can omit it.

## Provider work and retry boundaries

Checkout and Portal return URLs must use an exact allowlisted HTTPS host, with no credentials or nonstandard port. Access policies require a list of nonempty feature names and a map of integer limits.

Checkout must start outside an existing transaction on the actual Billing connection. It refuses before creating an account, reserving an attempt or calling the gateway, so a caller rollback cannot discard a provider idempotency key after its remote use. Before reserving a new Checkout attempt for an account with an existing live Stripe customer, Checkout reconciles current Stripe subscriptions through `SubscriptionReader` so a delayed webhook cannot hide an active subscription or grant a second trial; abandoned Checkouts with no Stripe subscriptions keep trial eligibility. When a new Checkout attempt receives a different `billingEmail` for an existing account, Checkout updates the local contact and synchronizes a live Stripe customer outside the transaction with the same observation fence used by `BillingContacts`; active pending Checkouts and blocking subscriptions still refuse without mutating the contact. Contact updates for a live Stripe customer also refuse an ambient transaction before the gateway or local mutation. Local-only contact creation and updates without a live Stripe customer (including provider-deleted accounts) still participate in the caller's transaction. A remote contact update locks the account after the provider call and synchronizes the provider again if the provider identity, deletion state, name or email changed meanwhile, so the last committed local contact is also the last one sent to Stripe.

Signed subscription notifications trigger a complete current-and-historical subscription read for the stored customer; their mutable status, prices and cancellation fields are not authoritative snapshots. The matching canonical subscription is applied, or an existing local subscription is canceled when absent from that complete listing. Older distinct events therefore cannot restore an older plan. Customer contact/deletion notifications retain their signed lifecycle handling.

`customer.updated` notifications apply the event's own name and email and record the event's provider `created` time on the account (`provider_customer_updated_at`). An event created before the last applied one is acknowledged and ignored, so a late retry of an older event cannot restore an earlier contact. Apply `2026_11_11_090000_nvl_billing_order_customer_updates.php` before deploying; `nvl:billing:doctor` reports `customer_event_order_schema` until it is applied.

Once Billing is enabled it suppresses Cashier's own routes, including `POST /stripe/webhook`, because Cashier's controller would answer Stripe with its default customer model instead of `BillingWebhooks`. Point Stripe only at the application endpoint that calls `BillingWebhooks::process()`. A host that needs Cashier's payment or webhook routes sets `nvl-billing.adoption.keep_cashier_routes` to `true`; `nvl:doctor` then warns (`adoption.cashier_webhook_route`) while Cashier's webhook route is registered next to Billing. `nvl-billing.adoption.cashier_routes = true` keeps its meaning and suppresses the routes even while Billing is disabled.

Billing migrations are reversible. Rolling back `…_complete_account_lifecycle_storage` and `…_bind_checkout_request_identity` drops `provider_deleted_at` and `pending_checkout_request_hash`; in the production environment both refuse with a `RuntimeException` while the accounts table holds rows, because provider-deletion facts and bound Checkout attempts cannot be recovered. `tenant_id` stays nullable after a rollback.

An exact processed receipt returns without another provider read. Subscription refresh starts outside a Billing transaction, validates provider customer identities and then locks/rechecks the observed account, subscription and items. When a concurrent callback or local write changes the observed rows first, the callback waits for it, observes the committed state and reads the provider again, up to three reads in total, so near-simultaneous events for one subscription are both acknowledged. State that keeps changing still refuses with `reconciliation_required`; retry with fresh provider facts. Provider failures and transactional persistence failures leave the receipt unprocessed for retry. Manual reconciliation through `BillingReconciler` uses the same observation fence for the account, all subscriptions and their items, and starts outside an ambient Billing transaction. Concurrent changes require a fresh retry. Disabled Billing rejects both reconciliation and webhook processing. Deleted provider customers are not refreshed, cannot open the Customer Portal, and receive local-only contact updates until the owner starts a new Checkout, which creates an idempotent replacement Stripe customer while preserving `trial_consumed_at` and subscription history; active customer identities remain immutable at the database level. When a subscription has no explicit type metadata, synchronization uses the configured `subscription_type`.

Tests and custom integrations that previously treated signed subscription payloads as the complete provider source must now bind or fake `SubscriptionReader` explicitly. No schema or dependency change is required.

## Retained history and host policy

Historical account/subscription foreign keys may cascade account deletion into subscription/item history; adoption preserves existing native foreign keys. Billing exposes no account hard-delete workflow. Retain financial account roots, use the provider-deletion marker for provider lifecycle, and prohibit raw deletion in host integrations. Any financial-history retirement or foreign-key replacement requires a separately reviewed host retention migration and backup; installing this release does not rewrite historical constraints.

Webhook event identifiers are retained as deduplication facts for the notifications Billing applies: `customer.updated`, `customer.deleted` and `customer.subscription.created|updated|deleted` for a customer stored locally. Other correctly signed notifications (for example `invoice.paid`) and notifications for unknown customers are acknowledged without a receipt or any local effect, so a redelivery is equally side-effect free. There is no automatic receipt expiry. Monitor storage growth and retain replay protection when designing host archival; deleting receipts makes those event identities eligible for processing again.

Entitlement states are deliberately conservative: active/trialing subscriptions and canceled subscriptions with a future term can grant the configured paid plan. Past-due, unpaid and paused subscriptions use the free policy; unresolved subscriptions block a second Checkout and must be managed through the portal. There is no configurable grace-state list. Hosts needing commercial grace must implement an explicit application entitlement policy without changing provider facts or bypassing Billing admission.

Event account identifiers and nullable historical tenant identifiers are not owner grants. Preserve the owner context or an application-owned account-to-owner mapping and re-authorize follow-up work; do not infer a native owner from nullable tenantId. Internal model registries and framework/container helpers follow the suite's application-scoped composition conventions; hosts customize documented contracts and configured models rather than replacing internal registry machinery.

Every distinct subscription notification performs a complete, paginated current provider listing before applying state. The Stripe reader also fetches every item page when a subscription's embedded item list is incomplete. This prevents stale signed snapshots from restoring old plans and truncated item lists from deleting synchronized items, at the cost of provider latency and rate-limit exposure. Budget webhook timeouts and provider retries accordingly; an already-processed receipt avoids the provider read. Strict Doctor checks enabled runtime, lifecycle/request schema, tables, price catalog and webhook signing secret.

See [events](docs/events.md), [upgrading](UPGRADING.md), [security](SECURITY.md) and [contributing](CONTRIBUTING.md).

## Configured root models

Set `nvl-billing.models.account` and `nvl-billing.models.subscription` before Laravel boots to concrete subclasses of `BillingAccount` and `BillingSubscription`. Native services, factories, relations and restoration resolve the frozen configured classes. Optional Cashier model adoption uses those same classes; native Billing relations do not require changing global Cashier models. Subscription items and webhook receipts retain their package classes.

Extensions retain native UUID keys, required casts, hidden recovery fields, query and persistence hooks and foreign keys. Root and technical records must use the same actual package connection and their configured native tables; selecting a separate connection or table only on a subclass is rejected before effects. Configure package-level `connection` and `tables` options instead. Model replacement does not adopt existing storage or alter the native schema contract.

Shared [service contracts, model extensions and composition](https://github.com/nvl-laravel-suite/laravel-suite/blob/main/docs/consumer-api.md) apply alongside the package-specific rules above.
