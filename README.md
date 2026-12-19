# Tom FreePBX Mobile Credit

FreePBX 17 module for PAYG prepaid balances and manually collected monthly contracts.

## Install or update on FreePBX 17

For an existing FreePBX 17 host, the supported one-line installer is:

```bash
curl -fsSL https://raw.githubusercontent.com/Spruhantom/Tom-free-pbx-mobile-credit/main/scripts/install-freepbx17.sh | sudo bash
```

Run it from an interactive SSH terminal. It checks PHP 8.2 and required extensions, asks for confirmation, backs up the current module files, installs/upgrades the module through `fwconsole` as the `asterisk` user, fixes ownership and reloads FreePBX. Take a full FreePBX backup first. This installs the module only; it does not install FreePBX/Asterisk, configure payment credentials, or enable live call charging. See [docs/INSTALL-FREEPBX17.md](docs/INSTALL-FREEPBX17.md) for requirements, options and recovery guidance.

## Product decisions

- GBP is stored as integer pence.
- PAYG uses prepaid credit and manual top-ups approved by an administrator.
- Contracts support monthly fixed-minute bundles and destination-scoped unlimited packages.
- SumUp Hosted Checkout and PayPal Checkout can collect customer PAYG top-ups online; payment credentials and card details are handled by the payment providers and never stored by this module.
- Manual top-up requests remain available as an administrator-approved fallback.
- Invoices are drafted, issued with an administrator-selected tax rate and marked paid against a manual reference.
- Published plan terms are immutable; revisions create new draft versions.

## Customer portal

- After installing the module and completing its database migration, the portal entry point is /admin/modules/tomfreepbxmobilecredit/portal.php on a typical FreePBX web root.
- Publish the portal only over HTTPS. Use the FreePBX web server's TLS configuration and your normal firewall/access controls.
- In the administration page, use Customer portal login to create one account login. The email must match the billing contact; passwords must be at least 12 characters. Share the initial password securely.
- Customers can view their balance, call history, invoices, statements, subscriptions and top-up request status.
- Invoice and statement downloads are PDF. PAYG top-up requests remain pending until an administrator verifies payment and approves them; requests never credit balances automatically.
- Portal sessions use random tokens stored as hashes, 12-hour expiry, secure/HttpOnly/SameSite cookies and per-email/per-IP login throttling.

## Billing reminders

- The daily worker is bin/tomfmc-daily.php. Configure PHP mail delivery before scheduling it.
- Copy contrib/tomfmc-billing.cron.example to /etc/cron.d/tomfmc-billing, replace the example sender address and verify delivery. The example runs daily at 08:00.
- Renewal notices are sent 7 days before, 1 day before and on the renewal date. Overdue reminders repeat weekly.
- Reminders do not collect payment or automatically suspend telephone service.

## SumUp online top-ups

- Customer portal PAYG users can purchase £1.00–£500.00 top-ups through SumUp Hosted Checkout. The browser is redirected to SumUp; this module does not collect or store card details.
- Configure these environment variables in the PHP-FPM/Apache environment used by FreePBX (do not commit them to Git): `TOMFMC_SUMUP_API_KEY`, `TOMFMC_SUMUP_MERCHANT_CODE`, `TOMFMC_PORTAL_BASE_URL` and `TOMFMC_VOUCHER_ENCRYPTION_KEY`. Add `TOMFMC_SUMUP_PUBLIC_KEY` to enable Apple Pay and Google Pay wallet buttons.
- `TOMFMC_PORTAL_BASE_URL` must be the full HTTPS base URL of the installed module directory, for example `https://pbx.example.com/admin/modules/tomfreepbxmobilecredit`. SumUp posts checkout status updates to `/sumup-webhook.php`.
- Generate a secure environment-file template with `bash scripts/generate-payment-keys.sh`. By default it writes to `~/.config/tomfmc/payments.env` with owner-only permissions; you can pass a different output path. It generates the shared voucher encryption key locally and leaves provider credentials blank for you to fill from the SumUp and PayPal dashboards.
- Keep the generated file outside the Git working tree, restrict access to the PHP/FreePBX service account, and load its values through your PHP-FPM pool, Apache environment or systemd service configuration. The script does not install credentials into the web server automatically. Do not commit the generated file.
- Store and back up `TOMFMC_VOUCHER_ENCRYPTION_KEY` securely: existing paid voucher PINs cannot be revealed if this key is lost. Do not regenerate or replace it after vouchers have been issued.
- Enable the SumUp API key and Hosted Checkout for the merchant. Use a SumUp sandbox merchant and sandbox API key for acceptance testing before switching to live credentials.
- SumUp webhooks are treated only as notifications. The server retrieves each checkout from the SumUp API and verifies PAID status, merchant code, checkout reference, GBP currency and exact amount before issuing one voucher in a database transaction. Repeated notifications cannot issue duplicate vouchers.
- The 12-digit voucher PIN is stored as a password hash for IVR redemption and separately encrypted at rest for authenticated customer retrieval. It is never sent in the webhook response or exposed in a payment redirect URL.
- SumUp Hosted Checkout sessions are time-limited. Customers can retry an expired or failed order by starting a new checkout. Manual top-up requests remain available.
- Requires PHP cURL and Sodium extensions, outbound HTTPS access to `api.sumup.com`, HTTPS on the customer portal, and the schema migrations (versions 7–9).
- Do not enable live payments until sandbox tests cover successful, declined, expired, mismatched-amount, wrong-currency, duplicate-webhook, delayed-webhook and database-failure cases.

### Apple Pay and Google Pay wallet checkout

- The customer portal offers SumUp Swift Checkout wallet buttons for Apple Pay and Google Pay when supported by the customer's browser/device and enabled for the SumUp merchant. Standard SumUp Hosted Checkout remains available as a fallback.
- In addition to the existing SumUp API key and merchant code, configure `TOMFMC_SUMUP_PUBLIC_KEY` with the public merchant key from the SumUp Dashboard (the `sup_pk_` key). This is a public browser key, not the private API key. Never expose `TOMFMC_SUMUP_API_KEY`.
- Register the customer portal's exact HTTPS domain in SumUp Dashboard > Settings > For developers > Payment wallets. Complete Apple Pay domain verification and Google Pay onboarding for production and sandbox as required by SumUp. Wallet availability is merchant- and browser-dependent; the portal only renders wallet methods returned as available by the Swift Checkout SDK.
- Wallet payments use a server-created non-hosted SumUp checkout. The browser SDK authorises Apple Pay or Google Pay and processes that checkout; the portal then asks the server to retrieve the checkout from SumUp and verify the merchant, checkout reference, GBP currency, exact amount and PAID status before issuing the voucher. The existing SumUp webhook can also fulfil a paid wallet checkout if the customer closes the page before the final portal confirmation.
- The wallet checkout is available only over HTTPS. Test on real supported devices/browsers with SumUp sandbox credentials. Apple Pay generally requires an Apple device/browser with an eligible Wallet card; Google Pay requires a supported browser/device and an eligible Google Pay payment method. A missing wallet button does not prevent customers using Hosted Checkout.
- Requires the SumUp public merchant key and SumUp wallet payment methods to be enabled for the merchant. No card or wallet credentials are collected or stored by the module.

## PayPal online top-ups

- Customer portal PAYG users can also choose PayPal Checkout for £1.00–£500.00 top-ups. PayPal handles the payer approval page; the module never collects card or PayPal passwords.
- Configure `TOMFMC_PAYPAL_CLIENT_ID`, `TOMFMC_PAYPAL_CLIENT_SECRET`, `TOMFMC_PAYPAL_MERCHANT_ID`, `TOMFMC_PAYPAL_WEBHOOK_ID` and `TOMFMC_PAYPAL_ENV` in the PHP-FPM/Apache environment. Set the environment to `sandbox` for testing and `live` only after acceptance testing.
- The PayPal app's webhook listener must be configured as `https://your-pbx.example.com/admin/modules/tomfreepbxmobilecredit/paypal-webhook.php` and subscribe to `PAYMENT.CAPTURE.COMPLETED`. Copy its webhook ID into `TOMFMC_PAYPAL_WEBHOOK_ID`.
- The PayPal merchant ID in `TOMFMC_PAYPAL_MERCHANT_ID` is checked against the payee returned by PayPal. Use the merchant ID belonging to the same account as the REST app credentials.
- The module creates Orders v2 orders with GBP amounts and a unique internal reference. On customer return, the server captures the order. Independently, PayPal webhook signatures are verified through PayPal's verification API; then the module retrieves the order and checks COMPLETED status, merchant ID, custom reference, exact GBP amount and completed capture before issuing a voucher.
- A browser redirect, webhook payload or customer-supplied order ID alone can never issue credit. Voucher issuance is transactional and idempotent. The PIN is hashed for IVR redemption and encrypted at rest for authenticated portal retrieval, using the same `TOMFMC_VOUCHER_ENCRYPTION_KEY` as SumUp.
- PayPal orders use the sandbox API unless `TOMFMC_PAYPAL_ENV=live` is explicitly configured. Requires PHP cURL and Sodium extensions and outbound HTTPS access to the selected PayPal API host.
- Keep SumUp and PayPal credentials separate. Configure each provider's own sandbox app/merchant and webhook endpoint. Test approved, cancelled, declined, duplicate webhook, delayed webhook, wrong merchant, wrong currency, amount mismatch, capture retry and database failure before enabling live payments.

## Telephone top-up IVR and voucher PINs

- The admin page can issue a 12-digit, single-use voucher PIN for an active PAYG account after an administrator independently confirms the customer's payment.
- The PIN is shown once, stored only as a password hash, and can be redeemed by calling the configured top-up feature code (example: *555), entering the account number and PIN with DTMF.
- The IVR credits the account and posts an idempotent ledger entry in one transaction. A voucher cannot be redeemed twice and vouchers expire after 90 days by default.
- Attempts are limited to 5 per account per 15 minutes. Configure the optional environment secret TOMFMC_IVR_HASH_KEY (at least 32 characters) to enable privacy-preserving per-caller throttling as well.
- Copy contrib/extensions_custom-tomfmc-topup-ivr.conf into a reviewed custom dialplan include, install the AGI adapter, record the two custom audio prompts, and route an internal feature code or a controlled inbound DID to the context. Never expose it to untrusted SIP peers.
- The example obtains the PIN from AGI channel variables rather than AGI command arguments, to avoid placing it in command-line/dialplan application arguments. Review Asterisk logging before enabling the IVR.
- Issue PINs only after payment is verified. This is a voucher redemption feature, not an IVR card-payment gateway.

## Contract overage billing and spend controls

- Configure the plan's overage rate in GBP per minute and its billing increment/connection fee when creating or revising a minute-bundle plan.
- Set a per-contract monthly overage cap in the Customers & Accounts tab. £0.00 disables overage.
- Before a call is authorised, the system reserves the maximum expected overage against the period cap. It uses remaining included minutes first, then the plan's overage rate for the excess. Calls are denied if the plan has no overage rate, the account cap is zero, or the maximum reservation would exceed the cap.
- Settlement releases unused reservation and records the actual overage. The period cap accounts for both settled charges and concurrent reservations.
- After the subscription period has ended and all overage calls are settled, use the Subscriptions tab to create a separate draft overage invoice. Review the call period and tax rate before issuing it. No automatic collection is performed.
- Overage charging and invoicing still require staging tests; do not enable on production until those tests pass.

## Asterisk call authorisation and PAYG rating

- Configure destination-prefix tariffs in the Call tariffs administration tab. Longest-prefix matching is used.
- Each call reservation snapshots the rate, connection fee and billing increment, so later tariff edits do not change an active call's charge.
- PAYG authorisation reserves the maximum charge before allowing a call, then refunds unused reservation and records the final charge at settlement.
- Contract minute bundles reserve from one shared included-minute pool for the subscription period. Unlimited packages are restricted to configured destination classes. Calls are denied if a minute bundle cannot reserve the requested maximum duration and configured overage limits would be exceeded.
- The local AGI adapter is agi/tomfmc-agi-v2.php. Copy it into Asterisk's AGI directory, set ownership and permissions for the Asterisk user, and set TOMFMC_MODULE_PATH if the module is not at /var/www/html/admin/modules/tomfreepbxmobilecredit.
- contrib/extensions_custom-tomfmc-example-v2.conf is an integration example only. Replace trunk names and adapt it to a custom outbound route after reviewing your FreePBX dialplan. Keep 999/112 on a dedicated emergency route. Do not edit generated FreePBX dialplan files.
- The adapter fails closed for paid calls when billing is unavailable. The example applies an absolute call timeout and settles on hangup. Do not enable the route until it has been tested on a staging PBX.

## Operations and staging validation

- Run the read-only stale reservation report with php bin/tomfmc-reconcile.php. It reports expired unsettled reservations and exits 2 when any are found. Use --json for monitoring integrations.
- The report never refunds PAYG credit or releases contract allowance. Match each uniqueid to the authoritative Asterisk CDR and confirm the call has ended before any manual correction.
- Follow docs/STAGING-RUNBOOK.md for the FreePBX 17/Asterisk staging test matrix, database-failure checks, concurrency tests and emergency-route validation.
- Do not place test calls to 999 or 112. Test the AGI bypass in an isolated dialplan context and coordinate any carrier-level test through the carrier's approved process.

## Administration and security

- FreePBX BMO administration for customers, extensions, PAYG balances, payments, plans, subscriptions, invoices, statements and destination tariffs.
- CSRF-protected admin actions, escaped output and auditable balance/payment operations.
- Restrict module ACL to trusted billing administrators. Configure the correct tax/VAT rate for your business; the module does not determine tax status.
- Run php tests/run.php and check GitHub Actions. A real FreePBX 17 / Asterisk / MariaDB staging test remains mandatory before production use.

## Important limitations

- Payment collection and subscription renewal preparation remain manual. Voucher PINs are issued only after verified payment.
- Emergency calls must remain on a separately configured emergency route and must not depend on billing database availability.
- The stale-reservation command is reporting-only; automated reservation recovery remains future work. Tariff versions are retained with effective dates and scheduled activation.
- Live call charging is opt-in and is not production-ready until staging, concurrency, failover and emergency-call tests are complete.


## Integration and payment acceptance testing

- Run the local AGI protocol checks with `php tests/integration/agi-protocol.php`; these verify the emergency bypass protocol and fail-closed handling without requiring a PBX.
- Use `docs/ACCEPTANCE-TESTING.md` for the FreePBX 17/Asterisk staging matrix and the opt-in SumUp/PayPal sandbox checkout runner. Sandbox runner commands require an isolated staging PBX and `TOMFMC_ACCEPTANCE_SANDBOX=1`.
- Automated checks do not replace real Asterisk/CDR testing, provider sandbox transactions, webhook delivery checks or wallet-device acceptance. Keep live charging and live payment credentials disabled until the documented exit criteria pass.
