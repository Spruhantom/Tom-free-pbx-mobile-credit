# Tom FreePBX Mobile Credit

FreePBX 17 module for PAYG prepaid balances and manually collected monthly contracts.

## Product decisions

- GBP, stored as integer pence.
- PAYG: prepaid credit and manually recorded top-ups, approved by an administrator.
- Contracts: monthly fixed-minute bundles or unlimited packages restricted to explicitly listed destination classes.
- Payments: manual collection only in this milestone. No card details or payment gateway credentials are stored.
- Monthly invoices are drafted, issued with an administrator-selected tax rate, then marked paid against a manual reference.
- Existing package terms are preserved by immutable plan versions; revisions create new drafts.

## Implemented in v0.2 development branch

- FreePBX 17 BMO controller using the FreePBX PDO database connection.
- Customer creation with contact/company/billing address and initial extension assignment.
- Extension assignment to existing accounts.
- PAYG balance adjustments with mandatory reason, transaction lock, ledger entry and audit record.
- Manual payment submission, pending queue, approval/rejection, and atomic balance/ledger/audit posting.
- Monthly package creation for fixed-minute bundles and destination-scoped unlimited plans.
- Package revisions create new draft versions rather than editing published versions in place.
- Contract subscriptions with start/end dates, calendar-month renewal dates, cancellation and manual renewal preparation.
- Subscription invoices with draft -> issued -> paid states, administrator-selected tax rate, manual payment reference and printable invoice view.
- Customer statements combine PAYG ledger activity with contract invoice charges and payments.
- CSRF token checks on administrative POST actions and output escaping in the administration views.
- PHP syntax and unit-test GitHub Actions workflow.

## Install / test status

The module targets FreePBX 17 and PHP 8.2+. The code has been committed to the development branch and CI is being used for PHP syntax and standalone unit checks. A clean FreePBX 17 staging installation, browser workflow test, permission/CSRF review and MariaDB integration test are still required before calling this release deployable.

## Important billing boundaries

- This milestone does not authorise calls, modify Asterisk dialplans, rate live CDRs or deduct call charges.
- PAYG top-ups and administrator adjustments affect balances; pending payments never credit balances.
- Manual top-ups and PAYG balance adjustments are restricted to PAYG accounts.
- Contract renewals are prepared by an administrator and remain pending payment; there is no automatic collection.
- Unlimited packages only include the destination classes explicitly configured by the administrator.
- Invoice tax/VAT treatment must be configured correctly for the operator's circumstances. The module does not determine VAT registration or legal tax treatment.
- Customer/admin screens are for authenticated FreePBX administrators with access to this module. Restrict module permissions to trusted billing staff.

## Standalone tests

`php tests/run.php`

See `docs/ROADMAP.md` for remaining work.
