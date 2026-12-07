# Changelog

## [1.0.0]

First release.

### Added
- LiqPay payment method for the Luma checkout: the customer pays on the LiqPay page.
- Signed server callback: invoice, "processing" status and order email after the payment; amount and currency are
  checked against the order.
- Customer return page that asks LiqPay for the payment status; an unpaid order is canceled and the cart restored.
- Cron that settles paid orders whose callback was lost.
- Online refunds from a credit memo, full and partial, in the order currency.
- Sandbox mode with its own key pair; the key pair used is remembered per payment.
- SHA3-256 (API version 7) and SHA-1 signatures.
- Translations: en_US, uk_UA, ru_RU.
