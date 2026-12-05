# PaymentsPayPal Architecture

`PaymentsPayPal` sits above `Payments` as a lazy pull-discovered gateway driver (`paymentsDriver => true`), communicating strictly through `Payments` contracts (`PaymentGatewayInterface`, `SubscriptionGatewayInterface`, `QuantitySubscriptionGatewayInterface`, `MarketplaceGatewayInterface`, `WebhookGatewayInterface`, `TransactionStatusGatewayInterface`, and `HttpTransportInterface`).

```mermaid
flowchart LR
    P["Payments Core"] -->|"lazy pull-discovery"| M["PaymentsPayPal"]
    M --> G["PayPalGateway"]
    G --> C["PayPalHttpClient (OAuth 2.0 Cache)"]
    G --> V["PayPalWebhookVerifier"]
    C -->|"HttpTransportInterface (SSRF-pinned)"| API["PayPal REST v2 / v1 API"]
    V --> C
```

## Key Design Invariants

- **OAuth 2.0 Token Caching:** `PayPalHttpClient` caches `client_credentials` bearer tokens per `(baseUrl, client_id, client_secret)` with a 60-second safety margin before expiry.
- **Return & Webhook Hardening:** `completeReturn()` validates order token equality, `custom_id` (`tx_hash`), currency, and settled amount before capturing; `PayPalWebhookVerifier` pins `PAYPAL-CERT-URL` to `https://*.paypal.com`, enforces replay tolerance, and calls `/v1/notifications/verify-webhook-signature`.
- **Financial Precision:** Formats `Money` values respecting PayPal zero-decimal currencies (`JPY`, `HUF`, `TWD`) and extracts `seller_receivable_breakdown` `paypal_fee` (`feeMinor`) and `net_amount` (`netMinor`).
