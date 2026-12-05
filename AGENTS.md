---
description: "Pure-PHP PayPal REST v2 payment gateway driver for Payments (Orders v2, partial capture/refund, Subscriptions v1, Partner Referrals, Payouts, and webhook verification)."
---

# PaymentsPayPal — Module Architecture & Engineering Guide

`PaymentsPayPal` (`trk/processwire-payments-paypal`) is a standalone, pure-PHP PayPal REST v2 gateway driver module for `Payments`.

## Strict Layering Rules

- Depends ONLY on `Payments` (`trk/processwire-payments`, which provides `Currency` `Money` values and `HttpTransportInterface`).
- Creates ZERO custom SQL tables, ZERO `Entries` blueprints, and ZERO frontend JS/CSS assets.
- Declares `'autoload' => false, 'singular' => true, 'paymentsDriver' => true` in `PaymentsPayPal::getModuleInfo()` so `Payments` discovers and boots it lazily on demand.
- Never reference sibling domain modules or competing payment gateway brands anywhere in code, docs, or tests (enforced by `tests/Unit/LayeringTest.php`).

## Verification Gates

```bash
php vendor/bin/wire version --json
./vendor/bin/phpstan analyse -c site/modules/PaymentsPayPal/phpstan.neon --no-progress --memory-limit=1G
php vendor/bin/wire test site/modules/PaymentsPayPal/tests --json
php vendor/bin/wire boost:validate --module=PaymentsPayPal --strict --json
```
