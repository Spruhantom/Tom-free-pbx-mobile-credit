# FreePBX 17 installation

## Requirements

- An existing, working FreePBX 17 installation. This script does not install FreePBX, Asterisk, Debian, or MariaDB.
- PHP CLI 8.2 with the `curl`, `sodium` and `pdo_mysql` extensions.
- Root access (normally through `sudo`), outbound HTTPS access to GitHub, and the FreePBX `asterisk` service account.
- A current, verified FreePBX backup before installing or upgrading.

## One-line install / update

Run this from an interactive SSH terminal on the FreePBX 17 server:

```bash
curl -fsSL https://raw.githubusercontent.com/Spruhantom/Tom-free-pbx-mobile-credit/main/scripts/install-freepbx17.sh | sudo bash
```

The script asks for confirmation before making changes. To run without the prompt after reviewing the script:

```bash
curl -fsSL https://raw.githubusercontent.com/Spruhantom/Tom-free-pbx-mobile-credit/main/scripts/install-freepbx17.sh | sudo bash -s -- --yes
```

The installer downloads the repository's `main` branch over HTTPS, checks the module identity and FreePBX 17 declaration, backs up any existing module directory under `/var/backups/tomfmc/`, places the module under `/var/www/html/admin/modules/tomfreepbxmobilecredit`, runs the FreePBX module install or upgrade command as the `asterisk` user, fixes FreePBX ownership and reloads configuration. It does not run OS package upgrades, change Asterisk dialplan/trunks, configure payment credentials, or expose the customer portal.

To install a reviewed branch or tag, set `TOMFMC_INSTALL_REF` before invoking the script. For a non-standard FreePBX module path, set `TOMFMC_MODULE_DIR`. Review the script before running it as root.

## After installation

1. Sign in to FreePBX and open **Admin → Module Admin → Tom FreePBX Mobile Credit**.
2. Complete the module database installation/migration if prompted and confirm the module is enabled.
3. Generate the private payment environment template with `bash scripts/generate-payment-keys.sh` from a local checkout, or create it separately using the documented secure procedure. Load its values into the PHP-FPM/Apache environment; the generator does not configure the web server.
4. Configure HTTPS and the customer portal base URL before publishing the portal. Configure SumUp/PayPal credentials and webhook URLs only after provider-side setup.
5. Follow [STAGING-RUNBOOK.md](STAGING-RUNBOOK.md) and test on a non-production PBX before enabling call charging or live payments.

## Recovery

The installer retains the previous module files in a timestamped directory under `/var/backups/tomfmc/`. A failed module database migration may require restoring the FreePBX database from the pre-install backup; restoring only the old PHP files does not roll back database changes. Check the installer output and FreePBX logs before retrying.
