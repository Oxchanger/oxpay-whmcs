# OxPay Crypto Payment Gateway for WHMCS 8.x

Accept global cryptocurrency payments — **USDT (TRC-20, TON, BEP-20, Polygon, Arbitrum, ERC-20), USDC, TON, SOL, BTC**, and more — natively in **WHMCS 8.x** using **OxPay by OxWallet / OxLabs**.

Supports both **Non-Custodial (Direct to Merchant Wallet)** and **Custodial (OxPay Merchant Vault)** settlement modes.

- **Website:** https://oxwallet.app/oxpay
- **Repository:** https://github.com/Oxchanger/oxpay-whmcs
- **License:** MIT

## Features

- Native WHMCS 8.x third-party payment gateway module (`APIVersion 1.1`)
- Creates hosted OxPay invoices via `POST /v1/pay/invoices`
- Supports invoice status lookup via `GET /v1/pay/invoices/{invoiceCode}`
- Strict HMAC-SHA256 webhook verification (`X-OxPay-Timestamp` + `.` + raw body signed with `Webhook Secret`, checked via `hash_equals`)
- Idempotent payment posting via `checkCbInvoiceID`, `checkCbTransID`, and `addInvoicePayment`
- Full logging of `PAID`, `OVERPAID`, `PARTIALLY_PAID`, `EXPIRED`, and `FAILED` statuses in WHMCS Gateway Log
- Built-in support for `webhook.test` verification events

## Requirements

- WHMCS 8.0 or newer
- PHP 7.4+ with `curl` and `json` extensions
- An OxPay merchant account at [oxwallet.app/oxpay](https://oxwallet.app/oxpay)

## Installation

1. Upload the `modules/` directory from this repository into the root directory of your WHMCS installation:
   - `modules/gateways/oxpay.php`
   - `modules/gateways/callback/oxpay.php`
2. In your WHMCS Admin Area, navigate to **Configuration -> Apps & Integrations** (or **Setup -> Payments -> Payment Gateways**).
3. Activate **OxPay Crypto Payment Gateway**.
4. Configure the module settings:
   - **OxPay API Base URL:** `https://oxwallet.app`
   - **OxPay API Key:** Paste your `oxp_live_...` or `oxp_test_...` key
   - **Webhook Secret:** Paste your OxPay HMAC-SHA256 webhook secret
   - **Custody Mode:** Choose Store Default, Non-Custodial, or Custodial
5. In your OxPay Merchant Dashboard, set the Webhook URL to:
   ```
   https://your-whmcs-domain.com/modules/gateways/callback/oxpay.php
   ```
6. Click **Send Test Webhook** in OxPay to verify connectivity (`{"ok": true, "message": "OxPay WHMCS webhook verified"}`).

## License

Released under the [MIT License](LICENSE). Copyright (c) 2026 OxWallet / OxLabs.
