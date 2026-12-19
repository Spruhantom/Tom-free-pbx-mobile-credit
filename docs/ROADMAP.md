# Development roadmap

## v0.1.0 - Billing foundation

- [x] FreePBX module metadata and BMO entry point
- [x] Initial customer/account/extension/plan/subscription/payment/ledger/usage/audit schema
- [x] GBP pence helpers and plan validation
- [x] Transactional manual payment policy and service
- [x] Standalone PHP tests

## v0.2.0 - Administration and account management

- [x] Customer creation with billing details and PAYG/contract account type
- [x] Extension assignment and PAYG ledger adjustments
- [x] Manual top-up submission and administrator approval/rejection
- [x] Versioned monthly minute-bundle and destination-scoped unlimited plans
- [x] Contract subscriptions, renewal dates and manual renewal preparation
- [x] Draft/issued/paid invoices and printable invoice views
- [x] Customer statements and CSRF-protected administration

## v0.3.0 - Customer portal and billing operations

- [x] Customer portal authentication, account-scoped access and login throttling
- [x] Customer balance, call history, invoice, statement and subscription views
- [x] Customer-submitted manual top-up requests and request status
- [x] Downloadable invoice and statement PDFs
- [x] Daily renewal reminders and weekly overdue-invoice reminders
- [x] Manual customer portal login provisioning from the admin page
- [ ] HTTPS deployment and customer browser acceptance testing
- [ ] Configure and verify SMTP/PHP mail delivery
- [ ] MariaDB integration and concurrent-login/top-up tests

## v0.4.0 - Asterisk call authorisation and PAYG rating

- [x] Destination-prefix tariff administration and longest-prefix matching
- [x] PAYG maximum-charge reservation and post-call refund/charge settlement service
- [x] Shared contract minute allowance reservation and reconciliation
- [x] Local AGI adapter and opt-in outbound route example
- [x] Emergency 999/112 billing bypass in the AGI adapter
- [x] Read-only expired call-reservation audit CLI and staging test runbook
- [ ] FreePBX/Asterisk staging integration, CDR/hangup and call-timeout verification
- [ ] Concurrent calls, interrupted AGI, duplicate hangup and database failover tests
- [ ] Verify emergency routes remain available when the billing database is unavailable
- [ ] Automated stale-reservation recovery (only after authoritative CDR matching and idempotent recovery design)
- [x] Single-use, hashed top-up voucher PINs and telephone IVR redemption
- [x] IVR account/caller attempt throttling and transactional PAYG ledger credit
- [x] Per-contract monthly overage spending caps and pre-call maximum-charge reservation
- [x] Overage settlement, unused reservation release and separate completed-period draft invoices
- [ ] FreePBX/Asterisk IVR integration and PIN secrecy/logging validation on staging
- [ ] Verify contract overage calculations, cap concurrency and completed-period invoicing on staging
- [x] Effective-dated tariff versions with preserved history and scheduled activation

**Live call charging remains opt-in and must not be enabled until staging and emergency-call checks are complete.**


## v0.5.0 - SumUp customer online top-ups

- [x] SumUp Hosted Checkout creation for authenticated PAYG customers
- [x] Server-side checkout retrieval and verification of merchant, reference, amount, currency and PAID state
- [x] Idempotent payment fulfilment and transactional single-use voucher issuance
- [x] Encrypted voucher PIN retrieval in the authenticated customer portal
- [x] SumUp payment order schema migration and configuration documentation
- [ ] SumUp sandbox end-to-end acceptance tests (success, failure, expiry, duplicate/delayed webhook, mismatches and retry)
- [ ] Live merchant onboarding and production credential deployment
- [ ] Customer email receipt/delivery and operational payment reconciliation


## v0.6.0 - PayPal customer online top-ups

- [x] PayPal Orders v2 order creation for authenticated PAYG customers
- [x] Server-side capture on customer return and verified PayPal webhook handling
- [x] PayPal order retrieval and merchant, reference, GBP amount and completed-capture checks
- [x] Idempotent voucher fulfilment and encrypted PIN retrieval in the customer portal
- [x] PayPal order schema migration, configuration documentation and amount validation tests
- [ ] PayPal sandbox end-to-end acceptance tests (approval, cancel, capture, webhook replay, delay, mismatch and retry)
- [ ] Live PayPal app/webhook onboarding and production credential deployment
- [ ] Payment reconciliation and refund/dispute handling policy


## v0.7.0 - Apple Pay and Google Pay wallets

- [x] SumUp non-hosted checkout creation for Swift Checkout wallet payments
- [x] Apple Pay and Google Pay wallet buttons using SumUp Swift Checkout SDK
- [x] Dynamic wallet availability detection; do not display unsupported methods
- [x] Account-scoped customer confirmation and server-side SumUp checkout verification
- [x] Reuse the existing idempotent SumUp voucher fulfilment and webhook flow
- [x] Document public merchant key, HTTPS and wallet domain onboarding
- [ ] Complete SumUp Apple Pay domain verification and Google Pay merchant onboarding
- [ ] Test Apple Pay and Google Pay sandbox payments on supported physical devices/browsers
- [ ] Validate webhook recovery when the customer closes the browser after wallet authorisation
- [ ] Complete live merchant approval and production wallet acceptance tests


## Integration acceptance milestone

- [x] Add local AGI protocol smoke tests for emergency bypass and fail-closed operation.
- [x] Run AGI protocol smoke tests in GitHub Actions.
- [x] Add an opt-in FreePBX staging CLI for creating and verifying SumUp and PayPal sandbox checkouts.
- [x] Document call-billing, payment webhook, idempotency, concurrency and recovery acceptance matrices.
- [ ] Execute the full FreePBX 17/Asterisk/MariaDB staging call matrix and retain redacted evidence.
- [ ] Execute SumUp and PayPal sandbox success, cancellation, replay, delayed webhook, mismatch and database-failure scenarios.
- [ ] Complete live merchant onboarding only after sandbox acceptance and operational reconciliation procedures.
- [ ] Complete Apple Pay and Google Pay physical-device wallet tests separately.
