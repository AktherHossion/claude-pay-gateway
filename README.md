# ClaudePay — accept payments on any platform

[ClaudePay](https://claude-pay.com) is a non-custodial payment gateway. Add it to any website, store, or billing system and start accepting **USDT / USDC (BEP-20, TRC-20, Binance), cards, and local wallets** — every method you enable shows up automatically. Money settles directly to the accounts you control; ClaudePay routes the checkout and tells your system the moment a payment is confirmed.

- **Website:** https://claude-pay.com
- **Support:** hello@claude-pay.com

## Integrate in 3 steps

You never touch wallets, private keys, or card data — you only make one API call and verify one webhook.

### 1. Create a checkout session
```http
POST https://claude-pay.com/api/v1/checkout-sessions
Authorization: Bearer YOUR_MERCHANT_API_KEY
Content-Type: application/json

{
  "amount": "25.00",
  "custom_id": "ORDER-123",
  "customer_email": "buyer@example.com",
  "return_url": "https://your-site.com/thank-you"
}
```
The response contains a `session_token`. Send the customer to:
```
https://claude-pay.com/checkout/?session=SESSION_TOKEN
```
They pick a payment method and pay on the secure ClaudePay checkout.

### 2. Receive the confirmation webhook
When the payment is confirmed, ClaudePay sends a signed `POST` to your webhook URL for the `payment_intent.paid` event. Verify the `X-Claude-Pay-Signature` (HMAC-SHA256 of `timestamp.body` using your webhook signing secret), then mark the order paid.

If a payment arrives slightly short (for example, a wallet/exchange withdrawal fee), the webhook reports the **actual amount received** so you can credit it as a partial payment instead of failing the order.

### 3. Done
Create your **Merchant API Key** (`payment-intents:create`) and your **Webhook** (event `payment_intent.paid`) in your ClaudePay dashboard.

## Ready-made integrations

| Platform | Folder | Notes |
|----------|--------|-------|
| **Dhru Fusion** | [`/dhru-fusion`](dhru-fusion) | Drop-in module — see the folder's README to install in minutes. |
| _Your platform_ | — | Need one for WHMCS, WordPress, or a custom stack? Email **hello@claude-pay.com** and we'll help you wire it up. |

## Security

- Every webhook is **HMAC-SHA256 signed** — verify the signature before crediting any order.
- Your keys, wallet credentials, and account secrets stay in your ClaudePay dashboard and never touch this integration code.
- Use a unique transaction reference to guard against duplicate processing.

## License
MIT — see [LICENSE](LICENSE).

## Questions
Open an issue here or email **hello@claude-pay.com**.
