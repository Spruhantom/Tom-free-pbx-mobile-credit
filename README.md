# Tom FreePBX Mobile Credit

A FreePBX 17 module foundation for prepaid PAYG credit and recurring monthly contracts.

## Selected product decisions

- Currency: GBP, stored as integer pence.
- Payments in the first release: manual recording and administrator approval only.
- Monthly packages: both fixed-minute bundles and destination-scoped unlimited packages.
- Allowances: destination classes such as UK landline and UK mobile, with configurable minute bundles and overage rules.
- Payment providers: intentionally deferred behind a future provider adapter.

## Current implementation

- FreePBX module metadata (module.xml) and BMO entry point.
- Initial InnoDB schema for customers, accounts, extension mappings, versioned plans, subscriptions, manual payments, ledger entries, allowance usage, call usage and audit events.
- GBP pence conversion and formatting helpers.
- Validation for monthly minute bundles and unlimited plans. Unlimited plans must explicitly list included destination classes; "unlimited" never means every destination by default.
- Manual payment state policy: pending -> approved or rejected. Approved and rejected payments cannot be reopened through the policy.
- Transactional manual payment service: approval locks the pending payment and account, credits the balance, writes a ledger entry and audit event in one transaction; rejection requires a reason and is audited. The service currently accepts PDO and still needs a verified FreePBX database adapter and permission-protected admin screens.
- Standalone PHP tests for money conversion, plan validation and manual payment transitions.
- Admin landing page clearly states that live call charging is not enabled.

## Important safety boundary

This is an early development foundation, not a production-ready billing module. The current version does not authorise calls, change Asterisk dialplans, rate live CDRs, collect payments or credit balances. Manual-payment approval service code is present, but is not yet wired to FreePBX's database connection or an administrator UI. It must not be exposed until the PDO adapter, authentication, permission checks and CSRF protection are implemented and tested.

Do not deploy against live customer calls. The Asterisk integration must reserve prepaid funds before call connection, settle against actual answered duration, handle concurrent calls atomically and fail closed for PAYG if the billing service is unavailable. Emergency and other legally protected calls must be explicitly excluded from ordinary credit blocking.

## Development and tests

Run standalone checks with: php tests/run.php

Initial compatibility target: FreePBX 17 / PHP 8.2+. Installation and upgrade behaviour must still be verified on a clean FreePBX 17 staging system.

See docs/ROADMAP.md for planned milestones.
