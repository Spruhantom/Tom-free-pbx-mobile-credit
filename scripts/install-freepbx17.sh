#!/usr/bin/env bash
# Install or update Tom FreePBX Mobile Credit on an existing FreePBX 17 host.
set -Eeuo pipefail

REPO="Spruhantom/Tom-free-pbx-mobile-credit"
BRANCH="${TOMFMC_INSTALL_REF:-main}"
MODULE="tomfreepbxmobilecredit"
MODULE_DIR="${TOMFMC_MODULE_DIR:-/var/www/html/admin/modules/$MODULE}"
FWCONSOLE="${FWCONSOLE:-/usr/sbin/fwconsole}"
ARCHIVE_URL="https://codeload.github.com/$REPO/tar.gz/refs/heads/$BRANCH"
BACKUP_ROOT="/var/backups/tomfmc"
WORK=""

log() { printf '[TomFMC] %s\n' "$*"; }
die() { printf '[TomFMC] ERROR: %s\n' "$*" >&2; exit 1; }
cleanup() { [[ -z "$WORK" ]] || rm -rf -- "$WORK"; }
trap cleanup EXIT

[[ $EUID -eq 0 ]] || die "Run as root, for example: curl ... | sudo bash"
[[ -f /etc/freepbx.conf && -x "$FWCONSOLE" ]] || die "FreePBX was not detected. This installer requires an existing FreePBX 17 system."
command -v curl >/dev/null 2>&1 || die "curl is required."
command -v tar >/dev/null 2>&1 || die "tar is required."
command -v runuser >/dev/null 2>&1 || die "runuser is required."
id asterisk >/dev/null 2>&1 || die "The asterisk service account was not found."
command -v php >/dev/null 2>&1 || die "PHP CLI is required."

PHP_VERSION="$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')"
[[ "$PHP_VERSION" == "8.2" ]] || die "FreePBX 17 module requires PHP 8.2; CLI PHP is $PHP_VERSION."
for extension in curl sodium pdo_mysql; do
    php -r "exit(extension_loaded('$extension') ? 0 : 1);" || die "Required PHP extension is missing: $extension"
done

if [[ "${1:-}" != "--yes" && "${1:-}" != "-y" ]]; then
    [[ -r /dev/tty ]] || die "Interactive confirmation is required. Re-run from a terminal, or pass --yes."
    printf '\nThis will install/update %s on this FreePBX host.\n' "$MODULE" > /dev/tty
    printf 'Take a full FreePBX backup first. Continue? [y/N] ' > /dev/tty
    IFS= read -r answer < /dev/tty || true
    [[ "$answer" =~ ^[Yy]([Ee][Ss])?$ ]] || die "Cancelled."
fi

[[ -d "$(dirname "$MODULE_DIR")" ]] || die "FreePBX module directory does not exist: $(dirname "$MODULE_DIR")"
mkdir -p "$BACKUP_ROOT"
chmod 700 "$BACKUP_ROOT"
WORK="$(mktemp -d)"
log "Downloading source from $REPO ($BRANCH)..."
curl --fail --silent --show-error --location --retry 3 --proto '=https' --tlsv1.2 "$ARCHIVE_URL" -o "$WORK/source.tar.gz"
tar -tzf "$WORK/source.tar.gz" | awk '
    !/^Tom-free-pbx-mobile-credit-[^/]+\// { exit 1 }
    /(^|\/)\.\.($|\/)/ { exit 1 }
' || die "Downloaded archive contains an unexpected path."
mkdir "$WORK/module"
tar -xzf "$WORK/source.tar.gz" --strip-components=1 -C "$WORK/module"
[[ -f "$WORK/module/module.xml" ]] || die "Downloaded archive is missing module.xml."
grep -Eq '<rawname>tomfreepbxmobilecredit</rawname>' "$WORK/module/module.xml" || die "Downloaded module identity did not match."
grep -Eq '<version>17\.0</version>' "$WORK/module/module.xml" || die "This module package does not declare FreePBX 17 support."

if [[ -e "$MODULE_DIR" || -L "$MODULE_DIR" ]]; then
    [[ -d "$MODULE_DIR" && ! -L "$MODULE_DIR" ]] || die "Refusing to replace a non-directory or symlink: $MODULE_DIR"
    BACKUP="$BACKUP_ROOT/$MODULE-$(date -u +%Y%m%dT%H%M%SZ)"
    log "Backing up the current module files to $BACKUP"
    mv -- "$MODULE_DIR" "$BACKUP"
fi

mkdir -p "$(dirname "$MODULE_DIR")"
if ! cp -a "$WORK/module" "$MODULE_DIR"; then
    [[ ! -d "${BACKUP:-}" ]] || mv -- "$BACKUP" "$MODULE_DIR"
    die "Could not place module files; previous files were restored when available."
fi
chown -R asterisk:asterisk "$MODULE_DIR"

log "Registering/upgrading the module with FreePBX..."
MODULE_ROW="$(runuser -u asterisk -- "$FWCONSOLE" ma list 2>/dev/null | awk -F'|' '$2 ~ /^[[:space:]]*tomfreepbxmobilecredit[[:space:]]*$/ {print; exit}' || true)"
if [[ -n "$MODULE_ROW" ]] && grep -Eqi 'Enabled|Disabled' <<<"$MODULE_ROW"; then
    runuser -u asterisk -- "$FWCONSOLE" ma upgrade "$MODULE"
else
    runuser -u asterisk -- "$FWCONSOLE" ma install "$MODULE"
fi
runuser -u asterisk -- "$FWCONSOLE" chown
runuser -u asterisk -- "$FWCONSOLE" reload

log "Installation completed. Module files: $MODULE_DIR"
if [[ -n "${BACKUP:-}" ]]; then
    log "Previous module files were retained at: $BACKUP"
fi
log "Next: open Admin > Module Admin and Mobile Credit. Configure payment credentials separately; this installer never changes payment secrets."
