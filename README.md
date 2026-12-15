# Tom FreePBX Mobile Credit

FreePBX 17 module for PAYG prepaid balances and manually collected monthly contracts.

## Product decisions

- GBP is stored as integer pence.
- PAYG uses prepaid credit and manual top-ups approved by an administrator.
- Contracts support monthly fixed-minute bundles and destination-scoped unlimited packages.
- Payment collection is manual. No card details or payment gateway credentials are stored.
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

## Asterisk call authorisation and PAYG rating

- Configure destination-prefix tariffs in the Call tariffs administration tab. Longest-prefix matching is used.
- Each call reservation snapshots the rate, connection fee and billing increment, so later tariff edits do not change an active call's charge.
- PAYG authorisation reserves the maximum charge before allowing a call, then refunds unused reservation and records the final charge at settlement.
- Contract minute bundles reserve from one shared included-minute pool for the subscription period. Unlimited packages are restricted to configured destination classes. Calls are denied if a minute bundle cannot reserve the requested maximum duration; overage charging is not implemented.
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

- Payment collection and subscription renewal preparation remain manual.
- Emergency calls must remain on a separately configured emergency route and must not depend on billing database availability.
- The stale-reservation command is reporting-only; automated reservation recovery, tariff effective dates and contract overage policy remain future work.
- Live call charging is opt-in and is not production-ready until staging, concurrency, failover and emergency-call tests are complete.
