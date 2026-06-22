# ClaudePay for Dhru Fusion

Accept payments on your Dhru Fusion install through [ClaudePay](https://claude-pay.com). Your customers can pay with USDT / USDC (BEP-20, TRC-20, Binance), cards, and local wallets — every method you've enabled. Money lands directly in the accounts you control.

- **Support:** hello@claude-pay.com

## Install

### 1. Drop the two files in place

| File | Where | Why |
|---|---|---|
| `claudepay.php` | Dhru's **`modules/gateways/`** folder | Makes ClaudePay appear in Payment Setup → Payment Gateways |
| `claudepaycallback.php` | Dhru's **web root** (same folder as `index.php` / `comm.php`) | Reachable at `https://your-dhru.com/claudepaycallback.php` — **not** under `/gateways/…` |

### 2. Activate in Dhru
Dhru admin → **Settings → Payment Setup → Payment Gateways → ClaudePay → Activate**, then fill:
- **API URL** — `https://claude-pay.com`
- **Merchant API Key** — create at `https://claude-pay.com/merchant/api-keys` with `payment-intents:create`
- **Webhook Signing Secret** — from the webhook you create next

### 3. Create the webhook in ClaudePay
ClaudePay → **Webhooks** → New:
- **URL** — `https://YOUR-DHRU-DOMAIN/claudepaycallback.php`
- **Events** — `payment_intent.paid` (optionally `payment_intent.refunded`)
- **Delivery format** — `signed_json` or `dhru_form` (both supported)

Paste the signing secret into the gateway's **Webhook Signing Secret** field. Use **Send test event** to confirm the wiring.

### 4. Test
Place a test order → choose ClaudePay → pay → the Dhru invoice flips to **Paid** automatically. A fee-shortfall payment is credited as the actual amount received (partial), never over-credited.

## Notes
- The checkout is hosted on `claude-pay.com`; this module never handles keys or card data.
- Add a new payment method later? Just enable it in ClaudePay — the same button starts offering it, no re-install.
- Refunds are issued from your ClaudePay dashboard.

## License
MIT.
