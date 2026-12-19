# FreePBX 17 / Asterisk staging runbook

This runbook is for an isolated staging PBX with test extensions, test trunks and non-production customer accounts. It is not a production deployment guide.

## Safety gates

- Keep live call charging disabled on production systems.
- Do not test by placing calls to 999 or 112. Validate the emergency bypass with a controlled dialplan test context and confirm the real emergency route is independent of the billing database. Coordinate any carrier-level emergency-route test through the carrier's approved test process.
- Use test balances and test customer data only. Back up the staging database before each test cycle.
- Keep the example route disabled until all required checks pass. Adapt a custom outbound route; never edit generated FreePBX dialplan files.
- Record the FreePBX, Asterisk, PHP and MariaDB versions with every test result.

## Preflight

1. Install the module on a disposable FreePBX 17 staging instance and complete the schema migration.
2. Confirm the AGI script is owned by the Asterisk service account, executable and readable by that account.
3. Confirm TOMFMC_MODULE_PATH points to the installed module directory when it is not in the default location.
4. Configure one test PAYG account, one minute-bundle account, one destination-scoped unlimited account and tariffs for controlled test destinations.
5. Confirm the outbound route is disabled by default and the normal emergency route is separate.
6. Run php tests/run.php and the repository PHP syntax workflow.
7. Confirm database time is UTC-consistent with PHP/Asterisk timestamps.

## Reservation audit

Run the read-only report as a FreePBX administrator:

    sudo -u asterisk php /var/www/html/admin/modules/tomfreepbxmobilecredit/bin/tomfmc-reconcile.php
    sudo -u asterisk php /var/www/html/admin/modules/tomfreepbxmobilecredit/bin/tomfmc-reconcile.php --json

Set TOMFMC_MODULE_PATH if the module is installed elsewhere. Exit codes: 0 means no expired unsettled reservations, 2 means stale reservations were found, and 1 means the report could not run. The report never changes a balance, allowance or reservation. Match each uniqueid to the authoritative Asterisk CDR and confirm the call has ended before any manual reconciliation. Do not refund or release allowance solely because a reservation expired.

## Test matrix

| Scenario | Controlled staging procedure | Expected result |
|---|---|---|
| PAYG answered call | Place a short call to a test destination with known tariff | One reservation; settlement charges the rated duration and refunds unused reservation |
| PAYG unanswered call | Route to a test endpoint that does not answer | Zero charge; full reservation refunded |
| Insufficient credit | Set balance below maximum reservation | Call denied before trunk execution; no lasting reservation or debit |
| Missing tariff | Use a destination with no matching active prefix | Paid call denied; no lasting reservation |
| Minute bundle | Place a short included-destination call | Shared allowance reserved, then reconciled to actual answered seconds |
| Out-of-scope contract destination | Use a destination class not included in plan | Call denied |
| Unlimited plan | Use an allowed class and then a disallowed class | Allowed class authorised; disallowed class denied |
| Duplicate settlement | Invoke hangup settlement twice with same uniqueid | Second settlement rejected; no duplicate usage or ledger entry |
| Duplicate authorisation | Reuse a uniqueid | Second authorisation rejected |
| Call timeout | Keep test call connected beyond configured maximum | Asterisk ends call; settlement caps billable seconds at authorised maximum |
| Interrupted AGI | Terminate the test AGI process during authorisation and during settlement | Paid authorisation fails closed; failed settlement remains visible for CDR-led reconciliation |
| Database unavailable | Block staging PBX database access during paid authorisation | Paid call denied; no bypass to trunk |
| Emergency bypass | In a dedicated test dialplan context, pass 999 and 112 as AGI test inputs while database access is blocked | AGI sets emergency bypass variables without loading the billing database; test context does not dial emergency services |
| Concurrent PAYG calls | Start two calls whose combined maximum reservations exceed available balance | At most the affordable call(s) are authorised; account never overspends |
| Concurrent minute-bundle calls | Start calls whose combined maximum reservations exceed remaining allowance | At most the calls fitting the shared allowance are authorised |
| Stale reservation report | Create an expired authorised test reservation in staging | CLI report lists it and exits 2; balances and allowance remain unchanged |
| Recovery verification | Match stale uniqueid to CDR and compare actual call end/duration | Operator can determine whether a controlled manual correction is justified |

## Top-up IVR and voucher tests

| Scenario | Controlled staging procedure | Expected result |
|---|---|---|
| Valid voucher | Issue a voucher for a test PAYG account, call the test feature code and enter account/PIN | Balance increases exactly once and one voucher ledger entry is recorded |
| Duplicate redemption | Redeem the same PIN again | Generic failure; no second credit |
| Wrong PIN | Enter an incorrect 12-digit PIN repeatedly | No credit; account throttling blocks after 5 attempts in 15 minutes |
| Expired voucher | Attempt redemption after its 90-day expiry | Generic failure; no credit |
| Concurrent redemption | Redeem one PIN from two calls simultaneously | Exactly one transaction succeeds |
| Unknown account | Enter a non-existent or non-PAYG account number | Generic failure; no account details disclosed |
| PIN log exposure | Inspect Asterisk full/verbose logs and AGI invocation traces during a test | PIN is not present in AGI arguments or logs; no card data is collected |

## Top-up IVR security and verification

Follow [IVR security and acceptance testing](IVR-SECURITY-AND-TESTING.md) for the full setup and PIN-secrecy procedure. The current controls require TOMFMC_IVR_HASH_KEY, enforce 5 attempts per account and 10 per caller in 15 minutes, clear the PIN channel variable after AGI retrieval, and stop local MixMonitor/Monitor recordings before PIN entry. Keep Asterisk AGI debug disabled.

After a successful test redemption, run the read-only verifier on the isolated staging PBX:

    sudo -u asterisk env TOMFMC_IVR_ACCEPTANCE=1 php tests/integration/ivr-redemption-audit.php --account-id=ACCOUNT_ID --voucher-id=VOUCHER_ID

The verifier must report exactly one matching ledger row and a balance matching that row. Use a dedicated account with no other balance activity. Inspect Asterisk logs and recording files manually; CI cannot validate the PBX's effective recording/logging configuration.

## Contract overage tests

| Scenario | Controlled staging procedure | Expected result |
|---|---|---|
| Under bundle | Call duration remains within included minutes | No overage charge |
| Cross allowance | Reserve a call that uses remaining bundle seconds and then overage | Included seconds are used first; only excess is rated |
| Overage disabled | Set account cap to £0.00 or leave plan overage rate unset | Call that exceeds allowance is denied |
| Cap reached | Set cap below the next call's maximum overage reservation | Call is denied before trunk execution |
| Concurrent cap reservations | Start simultaneous calls whose combined reservations exceed the monthly cap | Only affordable reservations are authorised |
| Short call settlement | End before maximum duration | Unused overage reservation is released and actual excess is charged |
| Overage invoice | Complete the period, settle all calls and create the overage draft | Draft includes settled overage totals once; no invoice is created while calls remain unsettled |

## Evidence to retain

For each scenario record the test ID, timestamp (UTC), software versions, test extension, destination class, uniqueid, expected outcome, observed outcome, relevant Asterisk log/CDR excerpt and database before/after values. Redact customer names, phone numbers, credentials and public IP addresses before attaching evidence to an issue.

## Exit criteria

Do not enable live call charging until every applicable test passes, emergency routing is proven independent of the billing database, duplicate and concurrency tests pass, and the operator has a documented recovery procedure. A passing PHP unit suite alone is not evidence of FreePBX/Asterisk integration readiness.

## Known boundaries

- The stale-reservation command is intentionally read-only; automated refund/release is not implemented.
- Automated stale-reservation recovery, tariff effective dates and automated payment collection remain out of scope.
- Voucher IVR and contract overage features are implemented as opt-in staging features, not production-certified.
- This runbook does not certify the PBX, carrier, emergency service route or tax treatment.
