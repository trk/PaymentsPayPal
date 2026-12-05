# PaymentsPayPal

> **Documentation:** [docs.totoglu.com/payments/driver-paypal/](https://docs.totoglu.com/payments/driver-paypal/)

Official pure-PHP PayPal REST v2 driver module for `Payments`, supporting PayPal Orders v2 hosted/overlay checkout (`CAPTURE` & `AUTHORIZE`), full and partial captures, authorization voids, full and partial refunds, PayPal Billing Subscriptions v1 (with per-seat quantity revision), marketplace split payments (`purchase_units[].payee` & `payment_instruction.platform_fees`), Partner Referrals sub-merchant onboarding, Payouts transfers, transaction status reconciliation, gateway fee & net settlement extraction, dispute/chargeback and external refund webhook synchronization, and official `/v1/notifications/verify-webhook-signature` verification.

---

## Requirements

- **PHP:** `>= 8.4`
- **ProcessWire:** `>= 3.0.271`
- **Module Dependencies:** `Payments` (`trk/processwire-payments`)

`PaymentsPayPal` creates zero custom SQL tables, zero `Entries` blueprints, and zero frontend JS/CSS bundles; all persistence, routing, and admin UI run through `Payments`.

---

## Installation

```bash
composer require trk/processwire-payments-paypal
php vendor/bin/wire module:install --name=PaymentsPayPal
```

Installing the module declares `'autoload' => false, 'singular' => true, 'paymentsDriver' => true` so `Payments` discovers and boots it lazily when `DriverRegistry` initializes.

---

## Quick Start

Configure an active gateway in `Setup > Payments > Gateways` selecting driver `'paypal'` (for example handle `paypal_main`):

```php
<?php

declare(strict_types=1);

use ProcessWire\Payments;
use Totoglu\Currency\Value\Money;
use Totoglu\Payments\Domain\PaymentIntentRequest;

$payments = Payments::requireInstance();

$transaction = $payments->purchase(new PaymentIntentRequest(
	amount: Money::fromMajor('49.50', 'USD'),
	gatewayHandle: 'paypal_main',
	payableModule: 'Licensing',
	payableType: 'license',
	payableId: '101',
	payableReference: 'LIC-101',
	idempotencyKey: 'lic-101-paypal-1',
	returnUrl: 'https://example.com/checkout/complete',
	description: 'Annual Pro License',
	customerEmail: 'buyer@example.com'
));
```

### Subscriptions, Quantity Revisions & Marketplace Splits

- **Subscriptions v1 & Seat Quantities:** Implements `SubscriptionGatewayInterface` and `QuantitySubscriptionGatewayInterface` (`subscribe()`, `switchPlan()`, `updateSubscriptionQuantity()`, `pauseSubscription()`, `resumeSubscription()`, `cancelSubscription()`).
- **Marketplace Splits (`MarketplaceGatewayInterface`):** Maps `PaymentIntentRequest::$platformFeeMinor` and `$splits` onto Orders v2 `purchase_units[].payee` and `payment_instruction.platform_fees`, onboards sellers via Partner Referrals (`createSubMerchantAccount()`), and sends seller payouts via PayPal Payouts (`createMarketplaceTransfer()`).
- **Transaction Reconciliation (`TransactionStatusGatewayInterface`):** Implements `fetchTransactionStatus()` for `payments:transactions:reconcile` and extracts `seller_receivable_breakdown` `feeMinor` / `netMinor` values.

---

## Configuration (`SchemaForm` Keys)

| Setting | Type | Default | Description |
|---|---|---|---|
| `client_id` | `string` | `''` | PayPal REST App Client ID. |
| `client_secret` | `password` (secret) | `''` | PayPal REST App Secret (encrypted via `SecretBox` or `$env:VAR`). |
| `webhook_id` | `string` | `''` | PayPal Webhook ID for `/v1/notifications/verify-webhook-signature`. |
| `brand_name` | `string` | `''` | Optional brand name shown on PayPal Checkout. |
| `webhook_tolerance_seconds` | `integer` | `300` | Maximum allowed timestamp drift (seconds, minimum `1`) for inbound webhooks. |
| `api_base_url` | `url` | `''` | Optional HTTPS `*.paypal.com` base URL override (defaults to PayPal Sandbox/Live REST URLs). |

---

## Hooks and Events

`PaymentsPayPal` hooks `Payments::registerDrivers` on `init()` to register `PayPalGateway`:

- All transaction, refund, dispute, and subscription events propagate through standard `Payments` hooks (`afterAuthorize`, `afterCapture`, `afterPurchase`, `afterRefund`, `afterDisputeOpened`, `afterDisputeResolved`, `afterVoid`, `afterFailure`, `afterSubscribe`, `afterPlanSwitch`, `afterCancel`, `afterInvoicePaid`, `afterPaymentFailed`, `onWebhookEvent`).
- Direct module access: `$modules->get('PaymentsPayPal')->gateway()` returns `PayPalGateway`.

---

## Security & Webhooks

- **Webhook Verification (`PayPalWebhookVerifier`):** Pins `PAYPAL-CERT-URL` to `https://*.paypal.com`, enforces `webhook_tolerance_seconds` replay drift, and verifies signatures against PayPal's `/v1/notifications/verify-webhook-signature` endpoint.
- **Return Validation:** `completeReturn()` checks order token equality, `custom_id` (`tx_hash`), currency, and settled amount before finalizing capture.
- **SSRF Transport (`PayPalHttpClient`):** Routes all OAuth 2.0 and REST calls over `Payments::http()` (`HttpTransportInterface`), enforcing HTTPS, DNS pinning, CIDR/CGNAT blocking, and disabled redirects.
- **Webhook Endpoint:** Point PayPal webhook notifications to `php vendor/bin/wire payments:webhook:url paypal_main` (`/_payments/webhook/{gatewayHandle}`).

---

## Architecture and Reference

- [API Reference](API.md) — Public methods on `PaymentsPayPal`, `PayPalGateway`, `PayPalHttpClient`, and `PayPalWebhookVerifier`.
- [Architecture Guide](docs/ARCHITECTURE.md) — OAuth 2.0 caching, webhook verification, precision rules, and Mermaid diagrams.
