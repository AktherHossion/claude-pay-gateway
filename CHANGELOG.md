# Changelog

## v1.0.0 — 2026-06-22
Initial public release of the ClaudePay integration kit.

- **General integration guide** — create a checkout session, redirect the customer, verify the signed webhook. Works on any website or billing system.
- **Dhru Fusion module** (`/dhru-fusion`) — drop-in gateway + webhook receiver.
- **Partial / fee-shortfall payments** — credits the actual amount received when a payment lands slightly under (e.g. a wallet withdrawal fee).
- **Every enabled method, one checkout** — crypto, cards, and local wallets, with no integration changes when you add a method.
- HMAC-SHA256 signed webhooks; both `signed_json` and `dhru_form` delivery formats supported.
