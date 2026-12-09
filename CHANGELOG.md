# Changelog

## [1.1.1]

### Added
- `yu_liqpay_payment_processed` event after a LiqPay status is applied to an order (callback, customer return,
  cron), with `order` and `liqpay_payment`. Observer errors are logged and do not fail the callback.
- `LiqPayPaymentInterface::getRawData()` / `setRawData()`: every field of the LiqPay callback or response.

### Changed
- `LiqPayPaymentInterface` has two new methods; custom implementations of it must add them.

## [1.1.0]

### Added
- Extension point for the LiqPay checkout request: the parameters are built by the
  `Yu\LiqPay\Model\Gateway\Request\CheckoutBuilder` composite (`Magento\Payment\Gateway\Request\BuilderComposite`),
  so other modules can add or replace parameters in `di.xml`. The request is signed after all builders run.
- Two-step payment: new "Payment Action" setting. With "Block funds" LiqPay blocks the amount on the customer's card
  (`action=hold`); the order goes to "processing" with a comment giving the charge deadline. "Capture Online" on an
  invoice charges the invoice total (`hold_completion`, once per order, partial allowed); canceling the order releases
  the block. A full charge made in the LiqPay account creates the invoice; a partial one is noted on the order.
  Funds blocked after the order was canceled are released automatically (retried by the cron).
- Cron `yu_liqpay_sync_blocked_payments`: picks up charges and releases made in the LiqPay account when their
  callback was lost. Runs hourly and asks LiqPay about each blocked order once a day.
- "Funds Blocked" order status (`yu_liqpay_funds_blocked`, processing state) for orders whose funds wait to be
  charged; it is replaced by the default processing status once the funds are charged or released.
- `Yu\LiqPay\Model\Gateway\Request\CaptureBuilder` composite for the `hold_completion` request.

### Changed
- `Yu\LiqPay\Model\CheckoutFormProvider` constructor: takes the request builder and the payment data object factory
  instead of the config, store manager and URL builder.
- `Yu\LiqPay\Cron\SyncPendingPayments` constructor: takes `Magento\Framework\Stdlib\DateTime\DateTime`.
- `Yu\LiqPay\Model\PaymentProcessor` constructor: takes `OrderLock` instead of the lock manager, and also
  `PaymentMatcher` and `HoldProcessor`.
- `XML_PATH_PENDING_LIFETIME` and `XML_PATH_LOCALE` constants moved from `CheckoutFormProvider` to
  `ExpiredDateBuilder` and `LanguageBuilder`.
- A builder that fails with an unexpected exception is logged and the customer sees "This order cannot be paid
  online." instead of an error page.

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
