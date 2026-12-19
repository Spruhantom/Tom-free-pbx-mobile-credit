# Integration and payment acceptance testing

This document separates automated checks from tests that require a real FreePBX
17/Asterisk staging PBX or provider sandbox accounts. None of these procedures
authorises live charging or live payment collection.

## 1. FreePBX 17 / Asterisk call-billing integration

### Required staging environment

- Disposable FreePBX 17 host with Asterisk and MariaDB.
- PHP 8.2 with cURL and Sodium.
- Dedicated test extensions, a test trunk or loopback destination, and test
  customer accounts. Never use production customer data.
- A current database and configuration backup.
- The module installed and migrated to schema version 9.
- A test-only outbound route based on
  \`contrib/extensions_custom-tomfmc-example-v2.conf\`. Replace trunk names and
  keep the route disabled until each check passes.

Record FreePBX, Asterisk, PHP and MariaDB versions and all test evidence in UTC.

### Local automated AGI protocol checks

These run in CI and do not need FreePBX or Asterisk:

    php tests/integration/agi-protocol.php

They exercise the AGI input/output protocol, verify that 999/112 take the
emergency bypass without loading the billing bootstrap, and verify that an
unknown operation fails closed. They do not prove that the live FreePBX
dialplan routes emergency calls correctly.

### Staging call test matrix

| Test | Procedure | Expected result |
|---|---|---|
| PAYG answered call | Place a short call to a controlled destination with a known tariff | One reservation; one rated usage row; unused reserve refunded |
| PAYG unanswered call | Route to a test endpoint that does not answer | No charge; full reserve refunded |
| Insufficient credit | Set balance below the maximum reservation | Call denied before trunk execution |
| No matching tariff | Call a controlled destination without an active prefix | Call denied; no balance debit |
| Duplicate authorisation | Reuse an Asterisk uniqueid | Second authorisation rejected |
| Duplicate hang-up | Trigger settlement twice for the same uniqueid | Second settlement rejected; no duplicate ledger/usage |
| Timeout | Keep a test call active beyond the configured maximum | Asterisk ends call; charge is capped at authorised duration |
| Concurrent PAYG calls | Start calls whose combined maximum reservations exceed the test balance | No overspend; only affordable reservations succeed |
| Contract allowance | Make included-destination calls up to and across the allowance boundary | Shared allowance is reserved and reconciled; overage only when enabled |
| Overage cap | Start simultaneous calls that would exceed the monthly cap | Excess reservations are rejected atomically |
| Database outage | Block billing DB access during a paid call authorisation | Paid call denied; no fail-open trunk access |
| Emergency bypass | In a dedicated non-dialling test context, pass 999 and 112 to AGI while DB access is blocked | Emergency flags are set without DB access; no actual emergency call is placed |
| Interrupted AGI | Terminate the AGI process during authorisation and settlement | Authorisation fails closed; unsettled calls are visible for CDR-led investigation |
| Stale reservation | Create an expired test reservation and run the read-only reconciliation CLI | Report identifies it; no automatic balance or allowance mutation |

Do not place test calls to 999 or 112. Prove the emergency dialplan is independent
of billing by inspecting the generated route structure and using a dedicated
test context that never dials the public emergency network. Coordinate any
carrier-level test only through the carrier's approved process.

The stale-reservation report is deliberately read-only. Do not automatically
release a reservation based only on age: match the uniqueid to authoritative
Asterisk CDR evidence and confirm that the call ended before considering a
manual correction.

### Exit criteria

Do not enable live call charging until the staging call matrix passes, CDR and
hang-up behaviour is verified, concurrency tests show no overspend, and the
emergency route remains available during a billing database outage.

## 2. SumUp and PayPal sandbox acceptance

### Safety and setup

- Use a dedicated staging PAYG account and a small test amount (for example
  100 pence).
- Set \`TOMFMC_ACCEPTANCE_SANDBOX=1\` only on the isolated staging host.
- Configure a SumUp sandbox API key and sandbox merchant code.
- Configure PayPal sandbox app credentials, merchant ID, webhook ID and
  \`TOMFMC_PAYPAL_ENV=sandbox\`.
- Configure the staging portal over HTTPS and set
  \`TOMFMC_PORTAL_BASE_URL\` to the module's HTTPS base URL.
- Keep the voucher encryption key backed up and do not rotate it after vouchers
  have been issued.
- Register the staging webhook URLs with the sandbox provider accounts.
- Never copy provider secrets into command arguments, logs, tickets or Git.

### Create a sandbox checkout

From the repository root on the staging FreePBX host:

    TOMFMC_ACCEPTANCE_SANDBOX=1 php tests/integration/payment-sandbox.php --provider=sumup --user-id=PORTAL_USER_ID --amount-pence=100

    TOMFMC_ACCEPTANCE_SANDBOX=1 php tests/integration/payment-sandbox.php --provider=paypal --user-id=PORTAL_USER_ID --amount-pence=100

The runner creates a provider checkout for the specified portal user and prints
the local order ID and approval URL. It does not print credentials or voucher
PINs. Complete the checkout using the provider's sandbox test payer, not a real
card or wallet.

The provider webhook must be able to reach the staging HTTPS endpoint. After
the payer completes the sandbox checkout, run the verification command using
the returned local order ID:

    TOMFMC_ACCEPTANCE_SANDBOX=1 php tests/integration/payment-sandbox.php --provider=sumup --user-id=PORTAL_USER_ID --verify=ORDER_ID

    TOMFMC_ACCEPTANCE_SANDBOX=1 php tests/integration/payment-sandbox.php --provider=paypal --user-id=PORTAL_USER_ID --verify=ORDER_ID

A successful result reports \`status=paid\` and \`voucher_issued=true\`. The PIN
is intentionally not displayed by this runner; retrieve it only through the
authenticated customer portal. Re-running verification must not create a
second voucher.

### Provider acceptance matrix

| Scenario | SumUp | PayPal | Expected result |
|---|---|---|---|
| Successful GBP payment | Complete a sandbox Hosted Checkout | Approve and capture a sandbox Orders v2 checkout | One paid order and one voucher |
| Customer cancellation | Expire/cancel before payment | Use the sandbox payer cancel path | No voucher |
| Declined/failed payment | Use provider sandbox decline scenario where available | Use a sandbox decline/failure scenario where available | No voucher |
| Duplicate notification | Replay the same sandbox webhook event | Replay the same signed sandbox webhook event | No duplicate voucher |
| Delayed notification | Complete payment, delay webhook delivery, then deliver it | Complete capture, delay webhook delivery, then deliver it | Exactly one voucher after verified fulfilment |
| Wrong amount/currency/reference | Use a controlled provider test order or test fixture | Use a controlled provider test order or test fixture | Verification rejects the mismatch |
| Wrong merchant | Use a checkout from a different sandbox merchant | Use a different sandbox payee merchant | Verification rejects the order |
| Database failure | Simulate DB failure during fulfilment on disposable staging | Simulate DB failure during fulfilment on disposable staging | No partial voucher; provider retry/re-verification can complete safely |
| Customer closes return page | Close browser after provider payment; rely on webhook | Close browser after approval/capture; rely on webhook | Webhook can fulfil once |
| Repeat verification | Run \`--verify\` twice | Run \`--verify\` twice | Still exactly one voucher |

Some negative cases require provider-generated sandbox events or a controlled
test fixture; do not edit a real order row to fake provider authority. Record
provider event IDs, local order IDs, voucher counts, timestamps and redacted
logs for each case.

### Wallets

Apple Pay and Google Pay are separate device/browser acceptance work. Complete
SumUp merchant domain verification and Google Pay onboarding, then test on
eligible physical devices with sandbox wallet credentials. The CLI runner above
covers Hosted Checkout and PayPal Orders; it does not emulate wallet devices.

### Production gate

Passing local CI or a sandbox smoke test is not production approval. Keep live
credentials disabled until all relevant provider scenarios pass, webhook
delivery is proven, reconciliation/refund/dispute procedures are documented,
and a production change has been explicitly approved.
