# Tom FreePBX Mobile Credit

A FreePBX module for customer billing with prepaid PAYG credit and recurring monthly contracts.

> Status: initial architecture and implementation plan. This repository was empty when development began; no production billing or call-control code is present yet.

## Goals

- Offer prepaid PAYG accounts and recurring monthly contract accounts.
- Rate calls from trusted Asterisk call records and configured rate tables.
- Prevent prepaid overspend by authorising and reserving funds before a call is connected.
- Reconcile reservations against actual answered-call duration and rated cost after hangup.
- Apply monthly allowances, included destinations, overage rates and recurring charges.
- Provide administrator controls, customer self-service, invoices, statements and audit history.
- Keep payment processing behind a provider interface; never store card numbers or CVV data.

## Initial compatibility target

- FreePBX 17 / Debian 12 as the initial development target.
- Asterisk compatibility to be confirmed against the selected FreePBX release and dialplan integration points.
- Use native FreePBX module conventions and BMO where appropriate.
- Do not overwrite generated FreePBX dialplan files. Integrate through supported hooks/custom dialplan includes and document regeneration/reload behaviour.

## Product model

### PAYG

Each customer account has a currency, integer minor-unit balance (for GBP, pence), credit limit (normally zero), low-balance threshold and optional auto-top-up policy.

1. An outgoing call reaches the billing authorisation hook.
2. The engine resolves the customer, destination and rate.
3. It calculates a conservative reservation using the configured minimum charge, billing increment, maximum call duration and/or available credit.
4. It atomically reserves funds and authorises the call only when policy permits.
5. On hangup, the CDR is rated using answered duration and tariff rules.
6. The reservation is reconciled into a final debit; unused reserved funds are released.
7. Failed, unanswered and cancelled calls follow explicit configurable charging rules.

A call must not be allowed to proceed merely because a balance was read earlier. Reservations must be transactional and safe under concurrent calls. If the billing service or database is unavailable, the default policy should fail closed for prepaid calls.

### Monthly contracts

A contract references a versioned plan containing:
- recurring price and billing interval;
- included destinations / call classes;
- included minutes or monetary allowance;
- allowance reset and rollover rules;
- overage rates and billing increments;
- fair-use and spend caps;
- contract start, renewal and end dates;
- cancellation, suspension and grace-period policy.

Monthly allowances must be consumed atomically. Calls outside the included allowance are either rated as overage or blocked according to the plan. Subscription invoices and payment status must be separate from call usage records.

## Core modules

- **Accounts:** customers, billing contacts, account status, linked extensions and DIDs.
- **Plans:** PAYG policies and versioned monthly packages.
- **Rates:** destination prefixes, call classes, effective dates, connection fees, per-minute rates and increments.
- **Authorisation:** pre-call policy checks and PAYG reservations.
- **Usage:** CDR ingestion, deduplication, rating and allowance consumption.
- **Ledger:** append-only credit, debit, reservation, release, refund and adjustment entries.
- **Subscriptions:** recurring billing periods, renewals, cancellation and payment retries.
- **Payments:** provider abstraction, verified webhooks, idempotency and reconciliation.
- **Invoices:** invoice numbering, tax configuration, credit notes and statements.
- **Portal:** customer balance, usage, invoices, plan and payment-method views.
- **Admin:** account management, plans, tariffs, exceptions, audit log and reports.

## Data and financial correctness

- Store GBP amounts as integer pence; never use floating-point arithmetic for money.
- Use database transactions and row-level locking for balance/allowance reservations.
- Maintain an immutable ledger; corrections are compensating entries, not edits to historical transactions.
- Enforce unique provider event IDs and unique CDR identifiers for idempotent processing.
- Record timestamps in UTC and display them in the configured local timezone.
- Keep raw CDR data, rated usage, invoice lines and ledger entries traceable to each other.
- Use explicit rounding, minimum-duration and billing-increment rules.
- Separate subscription charges, call usage, payment settlements, refunds and tax.

## Security and operational safeguards

- Use FreePBX permissions and CSRF protections for administrative actions.
- Validate and authorise all customer-facing requests server-side.
- Verify payment webhook signatures and reject replayed events.
- Never trust caller ID or an extension number alone as customer authentication.
- Protect payment credentials and secrets; never log them.
- Audit administrator balance changes, plan changes, suspensions and refunds.
- Provide backup/restore support and migration tests.
- Add rate limits to public portal and payment endpoints.
- Provide a configurable fail-open/fail-closed policy only where explicitly safe; prepaid authorisation defaults to fail closed.

## Suggested implementation phases

1. **Foundation:** module metadata, BMO entry point, schema migrations, permissions, settings and automated tests.
2. **Accounts and plans:** customer accounts, PAYG settings, monthly plans and extension/customer mapping.
3. **Rating and ledger:** tariff tables, append-only ledger, atomic reservation and settlement services.
4. **Asterisk integration:** pre-call authorisation, hangup/CDR reconciliation, duplicate protection and safe dialplan reloads.
5. **Monthly subscriptions:** billing periods, allowances, overage, invoices, renewal and failed-payment states.
6. **Payments and portal:** provider adapter, signed webhooks, customer portal and receipts.
7. **Hardening:** concurrency, failure injection, security review, upgrade/rollback and real PBX integration tests.

## Decisions still required

- Confirm FreePBX 17 as the first supported release.
- Confirm whether monthly contracts are fixed monthly allowances, bundles, or both.
- Choose payment provider(s) for one-off top-ups and recurring subscriptions.
- Define default UK and international tariffs, rounding and minimum charges.
- Decide whether PAYG auto-top-up and negative credit are permitted.
- Decide customer portal authentication method and whether customers manage multiple extensions.
- Confirm tax/VAT and invoice requirements with the operator's accountant.

## Important

This project is a billing and call-control foundation, not a payment institution or a substitute for telecoms, consumer, privacy, tax or payment-provider compliance review. Do not deploy against live customer calls until call authorisation, emergency-call exemptions, routing, failure behaviour, concurrency and billing reconciliation have been tested on a staging PBX.
