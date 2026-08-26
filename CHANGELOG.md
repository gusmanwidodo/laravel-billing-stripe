# Changelog

All notable changes to `laravel-billing-stripe` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added
- Initial Stripe payment provider for laravel-billing.
- `StripeProvider` implementing the `PaymentProvider` contract: Checkout Session
  `createCharge` (hosted URL), `Stripe-Signature` HMAC-SHA256 `verifyWebhook`
  with timestamp/replay tolerance, `parseWebhook` event mapping, and `refund`.
- Auto-registration into laravel-billing's provider registry; config
  (`secret_key`, `webhook_secret`, `success_url`, `cancel_url`, `as_default`,
  `signature_tolerance`).
- 12 tests (all HTTP mocked): Checkout Session, real signature verify +
  forged/tampered/replayed rejection, end-to-end settlement, event mapping,
  and refund.
