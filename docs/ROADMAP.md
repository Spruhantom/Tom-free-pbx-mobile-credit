# Development roadmap

## v0.1.0 - Billing foundation

- [x] FreePBX module metadata and BMO entry point
- [x] Initial customer/account/extension/plan/subscription/payment/ledger/usage/audit schema
- [x] GBP pence helpers and plan validation
- [x] Transactional manual payment policy and service
- [x] Standalone PHP tests

## v0.2.0 - Administration and account management

- [x] FreePBX PDO database connection and BMO admin controller
- [x] Customer creation with billing details and PAYG/contract account type
- [x] Extension assignment to customer accounts
- [x] PAYG balance adjustments with mandatory reason and ledger/audit entries
- [x] Manual payment submission and administrator approval/rejection screens
- [x] Manual payment approval atomically credits PAYG balance and posts ledger/audit rows
- [x] Monthly fixed-minute and destination-scoped unlimited package creation
- [x] Package editing by creating a new draft version
- [x] Contract subscriptions with start/end and next renewal dates
- [x] Manual renewal preparation and cancellation
- [x] Draft/issued/paid subscription invoices with tax-rate entry and manual payment reference
- [x] Printable invoice detail view
- [x] Customer statements combining PAYG ledger activity and contract invoice charges/payments
- [x] CSRF checks for administrative POST actions and escaped output in views
- [ ] Full FreePBX 17 staging install and browser workflow verification
- [ ] Verify module ACL behaviour with restricted administrator accounts
- [ ] MariaDB concurrency and transaction integration tests
- [ ] Migration/versioning and rollback-safe upgrade path

## v0.3.0 - Customer self-service and billing operations

- Customer portal authentication and account-level permissions
- Customer-visible balances, statements, invoices and payment instructions
- Scheduled renewal reminders and overdue invoice handling
- Customer contact and extension reassignment workflows
- Invoice PDF generation and configurable business identity/VAT details
- Admin exports and financial reconciliation reports

## v0.4.0 - Asterisk call rating and controlled PBX integration

- UK destination-prefix tariff management and effective dates
- Idempotent CDR ingestion and call rating
- Pre-call PAYG credit reservation and post-call settlement
- Monthly allowance reservation and usage reconciliation
- Supported FreePBX dialplan hooks with emergency-call exclusions
- Fail-closed PAYG authorisation when billing is unavailable
- Concurrency, duplicate-event and interrupted-call tests

**Live call charging remains disabled until staging, PBX integration, concurrency and emergency-call handling are proven.**
