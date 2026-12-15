# Development roadmap

## v0.1.0 - Billing foundation

- [x] FreePBX 17 module metadata and BMO entry point
- [x] Initial database schema for customers, accounts, plans, subscriptions, manual payments, ledger, usage and audit
- [x] GBP pence conversion helpers
- [x] Monthly minute-bundle and destination-scoped unlimited plan validation
- [x] Manual payment state policy (pending, approved, rejected)
- [x] Transactional manual payment service with account locking, balance credit, ledger entry and audit event
- [ ] Connect service to FreePBX database layer and protect approval UI with admin permissions and CSRF
- [x] Initial standalone PHP tests
- [ ] Verify module install/upgrade on a clean FreePBX 17 staging instance
- [ ] Add database migration/version tracking and rollback-safe upgrades

## v0.2.0 - Administration and accounts

- Customer and account CRUD with FreePBX admin permissions
- Extension-to-account assignment
- PAYG credit adjustment workflow with reason and audit event
- Manual payment submission and administrator approval screen
- Plan CRUD with immutable published plan versions
- Customer account statement and payment receipt

## v0.3.0 - Billing ledger and monthly subscriptions

- Transactional ledger posting with idempotency keys
- Payment approval and ledger credit in one database transaction
- Subscription lifecycle, billing periods and renewal queue
- Allowance counters per destination class and billing period
- Monthly invoices and failed/manual collection states

## v0.4.0 - Call rating and controlled PBX integration

- Import CDRs idempotently and reconcile rated usage
- UK destination-prefix tariff management and effective dates
- Pre-call authorisation and reservation service
- Asterisk integration using supported FreePBX extension points
- Fail-closed PAYG authorisation when billing is unavailable
- Emergency and legally required service exclusions
- Concurrency, duplicate-event and interrupted-call tests

**No live call blocking, charging or dialplan changes are enabled in v0.1.0.** PBX integration must be proven on staging before production use.
