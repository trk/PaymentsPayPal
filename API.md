# PaymentsPayPal API Reference

Public PHP API for `ProcessWire\PaymentsPayPal`, `Totoglu\PaymentsPayPal\PayPalGateway`, `Totoglu\PaymentsPayPal\PayPalHttpClient`, and `Totoglu\PaymentsPayPal\PayPalWebhookVerifier`.

---

## Module Facade: `ProcessWire\PaymentsPayPal`

Implements `Module`. Module metadata is declared in `PaymentsPayPal.info.php`: `autoload => false`, `singular => true`, `permanent => false`, `paymentsDriver => true`, `requires => ['PHP>=8.4', 'ProcessWire>=3.0.271', 'Payments']`.

| Method | Signature | Description |
|---|---|---|
| `wired` | `public function wired(): void` | Registers the `Totoglu\PaymentsPayPal` namespace when wired. |
| `init` | `public function init(): void` | Hooks `Payments::registerDrivers` lazily. |
| `gateway` | `public function gateway(): PayPalGateway` | Returns `PayPalGateway` bound to `Payments::http()`. |

---

## Gateway Driver: `Totoglu\PaymentsPayPal\PayPalGateway`

Implements `PaymentGatewayInterface`, `SubscriptionGatewayInterface`, `QuantitySubscriptionGatewayInterface`, `MarketplaceGatewayInterface`, `WebhookGatewayInterface`, and `TransactionStatusGatewayInterface`.

### Driver Identity & Capabilities

| Method | Return | Value / Notes |
|---|---|---|
| `__construct(?HttpTransportInterface $httpTransport = null, ?PayPalWebhookVerifier $explicitVerifier = null)` | `void` | Optional custom transport and webhook verifier injection for deterministic tests. |
| `driverKey()` | `string` | `'paypal'` |
| `driverLabel()` | `string` | `'PayPal'` |
| `http()` | `HttpTransportInterface` | Returns injected transport, `Payments::http()`, or `WireHttpTransport`. |
| `capabilities()` | `GatewayCapabilities` | `supportsOffsite`, `supportsOverlayCheckout`, `supportsPartialCapture`, `supportsPartialRefund`, `supportsVoid`, `supportsSubscriptions` = `true`; `isMerchantOfRecord`, `handlesTaxCalculation`, `handlesInvoicing`, `handlesCurrencyConversion`, `supportsOnsite`, `supportsSavedSources`, `supportsInstallments`, `supportsCustomerPortal`, `supportsZeroAmount` = `false`. |
| `configSchema()` | `array` | Defines `client_id`, `client_secret`, `webhook_id`, `brand_name`, `webhook_tolerance_seconds`, `api_base_url`. |

### Payment & Status Operations (`PaymentGatewayInterface` & `TransactionStatusGatewayInterface`)

| Method | Signature | Notes |
|---|---|---|
| `authorize` | `public function authorize(PaymentIntentRequest $request, array $gatewayConfig): TransactionOutcome` | Creates PayPal Order v2 with `intent: 'AUTHORIZE'`. |
| `purchase` | `public function purchase(PaymentIntentRequest $request, array $gatewayConfig): TransactionOutcome` | Creates PayPal Order v2 with `intent: 'CAPTURE'`. |
| `capture` | `public function capture(TransactionRecord $authTx, ?Money $amount, array $gatewayConfig): TransactionOutcome` | Full or partial authorization capture (`POST /v2/payments/authorizations/{id}/capture`), extracting `feeMinor` and `netMinor`. |
| `void` | `public function void(TransactionRecord $authTx, array $gatewayConfig): TransactionOutcome` | Voids uncaptured authorization (`POST /v2/payments/authorizations/{id}/void`). |
| `refund` | `public function refund(TransactionRecord $paidTx, ?Money $amount, string $reason, array $gatewayConfig): TransactionOutcome` | Full or partial capture refund (`POST /v2/payments/captures/{id}/refund`). |
| `completeReturn` | `public function completeReturn(TransactionRecord $tx, array $requestData, array $gatewayConfig): TransactionOutcome` | Verifies order token, hash, currency, and amount; captures or authorizes approved orders and extracts `capture_id`, `authorization_id`, `feeMinor`, and `netMinor`. |
| `fetchTransactionStatus` | `public function fetchTransactionStatus(TransactionRecord $tx, array $gatewayConfig): TransactionOutcome` | Read-only `GET /v2/checkout/orders/{id}` status query for stale transaction reconciliation. |

### Subscriptions (`SubscriptionGatewayInterface` & `QuantitySubscriptionGatewayInterface`)

| Method | Signature | Notes |
|---|---|---|
| `createSubscription` | `public function createSubscription(array $payload, array $gatewayConfig): array` | Creates subscription (`POST /v1/billing/subscriptions`) returning `subscriptionId`, `customerId`, `status`, `approve_url`, and `raw`. |
| `switchPlan` | `public function switchPlan(string $subscriptionExternalId, string $newPlanRef, array $gatewayConfig): array` | Revises plan (`POST /v1/billing/subscriptions/{id}/revise`). |
| `updateSubscriptionQuantity` | `public function updateSubscriptionQuantity(string $subscriptionExternalId, int $quantity, array $gatewayConfig): array` | Updates seat/unit quantity (`POST /v1/billing/subscriptions/{id}/revise`). |
| `pauseSubscription` | `public function pauseSubscription(string $subscriptionExternalId, array $gatewayConfig): array` | Suspends subscription (`/suspend`). |
| `resumeSubscription` | `public function resumeSubscription(string $subscriptionExternalId, array $gatewayConfig): array` | Activates subscription (`/activate`). |
| `reactivateSubscription` | `public function reactivateSubscription(string $subscriptionExternalId, array $gatewayConfig): array` | Fetches remote status (`GET /v1/billing/subscriptions/{id}`): returns `active` with `cancelAtPeriodEnd => false` when already `ACTIVE`, delegates to `resumeSubscription()` (`/activate`) when `SUSPENDED`, or throws `WireException`. |
| `cancelSubscription` | `public function cancelSubscription(string $subscriptionExternalId, bool $immediately, array $gatewayConfig): array` | Cancels immediately (`POST /v1/billing/subscriptions/{id}/cancel`, `cancelAtPeriodEnd => false`) when `$immediately` is `true`, or returns deferred cancellation (`cancelAtPeriodEnd => true`, `deferred => true`) with zero HTTP calls when `false`. |
| `customerPortalUrl` | `public function customerPortalUrl(string $customerExternalId, string $returnUrl, array $gatewayConfig): string` | Throws `WireException`; `Payments` automatically uses its signed local self-service portal (`/_payments/portal/{token}`). |

### Marketplace Splits, Partner Referrals & Payouts (`MarketplaceGatewayInterface`)

| Method | Signature | Notes |
|---|---|---|
| `createSubMerchantAccount` | `public function createSubMerchantAccount(array $payload, array $gatewayConfig): array` | Creates a PayPal Partner Referral (`POST /v2/customer/partner-referrals`) returning the seller `onboardingUrl`. |
| `createTransfer` | `public function createTransfer(string $destinationAccountId, Money $amount, string $sourceTransactionRef, array $gatewayConfig, array $metadata = []): array` | Sends a payout transfer via PayPal Payouts (`POST /v1/payments/payouts`). `createOrder()` also maps `PaymentIntentRequest::$splits` and `platformFeeMinor` onto `purchase_units[].payee` and `payment_instruction.platform_fees`. |

### Webhooks (`WebhookGatewayInterface`)

`verifyAndParseWebhook(string $rawBody, array $headers, array $gatewayConfig): WebhookEvent` verifies transmission headers, `paypal.com` certificate host pinning, timestamp replay tolerance, and `POST /v1/notifications/verify-webhook-signature`, then normalizes order, capture (with `feeMinor`/`netMinor`), refund (`$refund`), dispute (`$dispute`), and subscription (`_subscription`) events.

---

## HTTP Client & Webhook Verifier

### `Totoglu\PaymentsPayPal\PayPalHttpClient`

- Constants: `BASE_URL_LIVE = 'https://api-m.paypal.com'`, `BASE_URL_SANDBOX = 'https://api-m.sandbox.paypal.com'`.
- `__construct(HttpTransportInterface $transport, ?callable $clock = null)`
- `resolveBaseUrl(array $gatewayConfig): string` — Resolves live/sandbox URL from `_mode`/`mode` (or validates `api_base_url` override).
- `public static function validateBaseUrl(string $rawUrl): string` — Enforces HTTPS on `paypal.com`/`*.paypal.com`, port 443, and zero embedded credentials.
- `obtainAccessToken(array $gatewayConfig, int $timeoutSeconds = 15, bool $forceRefresh = false): string` — Caches OAuth 2.0 `client_credentials` tokens keyed by `(baseUrl, client_id, client_secret)` and supports forced refresh on `401`.
- `clearTokenCache(): void`
- `request(string $method, string $path, array $gatewayConfig, ?array $payload = null, string $requestId = '', int $timeoutSeconds = 20): array`
- `public static function extractErrorMessage(array $decoded, int $httpStatus, string $fallback): string`

### `Totoglu\PaymentsPayPal\PayPalWebhookVerifier`

- Constants: `DEFAULT_TOLERANCE_SECONDS = 300`, `MAX_PAYLOAD_BYTES = 1_048_576`.
- `__construct(PayPalHttpClient $client, ?callable $clock = null)`
- `verify(string $rawBody, array $headers, array $gatewayConfig): array` — Validates all 5 required `PAYPAL-*` transmission headers, cert-URL host/path, positive replay tolerance, and `POST /v1/notifications/verify-webhook-signature`.
- `public static function assertValidCertUrl(string $certUrl): void` — Enforces HTTPS on `paypal.com`/`*.paypal.com` under `/v1/notifications/certs/`.
