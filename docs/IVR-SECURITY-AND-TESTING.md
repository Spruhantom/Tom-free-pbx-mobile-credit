# Telephone top-up IVR: security and acceptance testing

This guide covers the *555 telephone voucher redemption flow. It is for an
isolated FreePBX 17/Asterisk staging system. Do not use production customer
accounts or real payment credentials while testing.

## Changes in this milestone

- AGI variable retrieval now sends a correctly terminated AGI command.
- The PIN is never included in AGI arguments, application names, log messages,
  audit details or command output. The AGI clears the channel PIN variable as
  soon as it has read it.
- The dialplan stops Asterisk MixMonitor and Monitor recordings before the
  caller enters the PIN. It clears PIN/account/caller channel variables again
  on completion and hang-up.
- Malformed PINs and unknown account numbers are counted as failed attempts;
  they cannot bypass throttling by failing dialplan validation first.
- Account throttling: 5 attempts per account in a rolling 15-minute window.
- Caller throttling: 10 attempts per caller in a rolling 15-minute window,
  across accounts. A MySQL/MariaDB advisory lock serialises attempts for the
  same caller so concurrent calls cannot race past this limit.
- Caller IDs are stored only as a keyed HMAC-SHA256 hash. A 32-character
  minimum secret is mandatory.
- Expired vouchers are not eligible for redemption. Voucher consumption,
  account balance update, ledger insertion and audit entry occur in one
  database transaction. A unique ledger idempotency key and conditional
  voucher state update prevent duplicate credit.

## Required secret

Configure \`TOMFMC_IVR_HASH_KEY\` in the PHP environment used by the AGI process.
Generate a key on the PBX and store it in the protected service environment:

    openssl rand -hex 32

Do not paste the generated value into Git, a dialplan, a command argument,
ticket, chat, or log. Set the value in the Asterisk/FreePBX service environment
used by the PHP AGI process and restart/reload the relevant service according
to the host's service configuration. The key is now mandatory; voucher
redemption fails closed if it is missing or shorter than 32 characters.
Keep it stable: changing it resets the caller-throttle identity history, though
it does not affect voucher PIN hashes.

Caller ID can be spoofed on some trunks. The caller-wide limit is defence in
depth, not caller authentication. Restrict the IVR to authenticated internal
extensions or a trusted inbound route. The per-account limit remains the
primary brute-force control.

## Asterisk installation

1. Install the module and complete its database migration on a disposable
   FreePBX 17 staging PBX.
2. Copy \`agi/tomfmc-agi-v2.php\` into the configured Asterisk AGI directory.
   Make it executable and readable by the Asterisk service account. Confirm
   the Asterisk user can read the module's \`lib/bootstrap.php\`.
3. Copy \`contrib/extensions_custom-tomfmc-topup-ivr.conf\` to the Asterisk
   custom configuration directory.
4. Include the IVR context from \`[from-internal-custom]\` (or the equivalent
   authenticated custom context in the site's FreePBX dialplan). Do not expose
   it to unauthenticated SIP peers or an untrusted public inbound route.
5. Reload the dialplan and confirm the context is loaded:

       fwconsole reload
       asterisk -rx "dialplan show tomfmc-topup-ivr"

6. Confirm \`TOMFMC_MODULE_PATH\` is correct if the module is not installed at
   \`/var/www/html/admin/modules/tomfreepbxmobilecredit\`.
7. Configure \`TOMFMC_IVR_HASH_KEY\` in the AGI process environment. Verify it
   is present without printing its value.
8. Check that the staging PBX has the required success/failure audio prompts.
   Missing prompts must not change redemption state.

The sample uses *555. Choose an internal feature code that does not conflict
with existing FreePBX feature codes.

## PIN secrecy: logging and recordings

### Required Asterisk settings

- Keep AGI protocol debugging disabled. From the Asterisk CLI run:

      agi set debug off

  Do not enable AGI debug during voucher redemption testing or production.
  AGI debug can log the response to \`GET VARIABLE TOMFMC_PIN\`, which contains
  the PIN even though the AGI script itself does not print it.
- Do not enable DTMF debugging or a DTMF logger channel that records digits.
  Review the active \`logger.conf\` configuration and any custom loggers.
- The dialplan calls both \`StopMixMonitor()\` and \`StopMonitor()\` before
  \`Read(TOMFMC_PIN,...)\`. Do not add a \`MixMonitor()\` or \`Monitor()\` after
  this point in the IVR.
- Do not attach an external recorder, SIPREC session, SBC recording, carrier
  recording or third-party call analytics to the PIN-entry segment. The local
  Asterisk stop applications cannot control recorders outside this PBX.
- Never add the PIN to a \`NoOp()\`, \`Verbose()\`, \`System()\`, AGI argument,
  shell command, CDR field, custom event or audit detail.

### Staging verification

Use a dedicated test voucher and a known test PIN. Do not include the PIN in
the test report.

1. Before the test, record the start time in UTC and identify all active
   Asterisk log files and local call-recording directories.
2. Confirm AGI debug is off and DTMF debugging is not enabled.
3. Start a test call, enter the account number and PIN, and complete a valid
   redemption. Confirm the call succeeds.
4. Search the Asterisk \`full\`, \`messages\`, \`security\` and any enabled DTMF
   logs for the exact test PIN. Search the AGI invocation trace and application
   logs as well. The result must be no matches.
5. Inspect the associated local MixMonitor/Monitor recording. Its recording
   must stop before PIN entry; the DTMF PIN must not be audible or recoverable.
   If a recorder continues through PIN entry, do not deploy this context.
6. Repeat with a failed PIN. Confirm neither the failed PIN nor the valid PIN
   appears in logs, recordings, CDRs or audit details.
7. Confirm the AGI invocation contains only the operation name
   (\`redeem\`), never the account PIN.

The static CI test checks the code boundary and dialplan ordering. Only this
real staging inspection can verify the effective logger, recording and AGI
debug configuration on the PBX.

## Redemption acceptance matrix

Use a dedicated staging PAYG account and vouchers issued for small test values.
Record the account balance before and after each test.

| Test | Procedure | Expected result |
|---|---|---|
| Valid PIN | Enter a valid, unexpired voucher for the test account | One successful redemption; balance increases by the voucher amount |
| Leading zero | Redeem a valid 12-digit PIN beginning with zero | PIN is accepted; no numeric conversion truncates it |
| Wrong PIN | Enter five incorrect PINs for one account within 15 minutes | No credit; subsequent attempt is rate-limited |
| Caller limit | From one authenticated test caller, make 10 attempts across multiple test accounts within 15 minutes | Caller is rate-limited across accounts |
| Anonymous caller | Repeat with withheld caller ID | Attempts share the anonymous caller bucket and remain throttled |
| Unknown account | Enter a non-existent account number with a 12-digit PIN | Generic failure; attempt is counted against caller |
| Malformed PIN | Enter fewer than 12 digits or abandon PIN entry | Generic failure; attempt is counted against caller/account |
| Expired voucher | Set a staging voucher expiry into the past, then attempt redemption | Generic failure; no balance or ledger change |
| Reuse | Redeem a voucher successfully, then try the same PIN again | Second attempt fails; no additional credit |
| Concurrent reuse | Place two simultaneous calls and redeem the same PIN | Exactly one call succeeds and one ledger row exists |
| Wrong account | Try a valid voucher against another account | Generic failure; original voucher remains usable by its owner |
| Database unavailable | Interrupt staging DB access during redemption | No partial credit; call receives generic failure |
| PIN secrecy | Inspect logs, AGI traces and recordings as described above | No PIN exposure |

### Verify exactly-once credit

After a successful test redemption, run the read-only verifier as the Asterisk
service account (adjust the module/repository path as required):

    sudo -u asterisk env TOMFMC_IVR_ACCEPTANCE=1 php tests/integration/ivr-redemption-audit.php --account-id=ACCOUNT_ID --voucher-id=VOUCHER_ID

The verifier checks that:

- the voucher belongs to the specified account and is marked redeemed;
- a caller HMAC, not the caller number, is stored on the voucher;
- exactly one ledger row exists for \`topup_voucher:VOUCHER_ID\`;
- the ledger amount matches the voucher value; and
- the isolated test account balance equals the ledger's balance-after value.

Use an isolated account with no other balance activity while running this check.
The verifier is read-only and never displays the PIN.

## Automated checks

Run from the repository root:

    php tests/run.php
    php tests/integration/ivr-security.php

GitHub Actions runs these checks and PHP syntax validation. They are regression
checks, not a substitute for an actual FreePBX 17/Asterisk/MariaDB call test.

## Production gate

Do not enable the IVR for customers until the staging matrix passes, PIN secrecy
has been checked against the PBX's real logging and recording configuration,
caller/account throttling is verified, concurrent redemption proves exactly
one credit, and the operator has retained redacted evidence. Never perform
tests by calling 999 or 112.
