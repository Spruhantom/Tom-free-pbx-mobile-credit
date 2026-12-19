#!/usr/bin/env bash
#
# Generate a private environment-file template for Tom FreePBX Mobile Credit.
# Provider credentials are deliberately left blank; obtain them from each
# provider's dashboard. This script never prints the generated encryption key.
#
set -Eeuo pipefail

CONFIG_DIR="${XDG_CONFIG_HOME:-$HOME/.config}/tomfmc"
OUTPUT="${1:-$CONFIG_DIR/payments.env}"

command -v openssl >/dev/null 2>&1 || {
    printf '%s\n' "ERROR: OpenSSL is required to generate a secure key." >&2
    exit 1
}

if [[ -e "$OUTPUT" || -L "$OUTPUT" ]]; then
    printf 'ERROR: Refusing to overwrite existing file: %s\n' "$OUTPUT" >&2
    printf '%s\n' "Choose another path or back up the existing file first." >&2
    exit 1
fi

if [[ $# -eq 0 ]]; then
    mkdir -p -- "$CONFIG_DIR"
    chmod 700 "$CONFIG_DIR"
else
    mkdir -p -- "$(dirname -- "$OUTPUT")"
fi
umask 077

TEMP_FILE="$(mktemp "${OUTPUT}.tmp.XXXXXXXX")"
cleanup() {
    [[ -z "${TEMP_FILE:-}" ]] || rm -f -- "$TEMP_FILE"
}
trap cleanup EXIT

VOUCHER_KEY="$(openssl rand -base64 32)"
IVR_HASH_KEY="$(openssl rand -hex 32)"

cat > "$TEMP_FILE" <<EOF
# Tom FreePBX Mobile Credit payment configuration
# Keep private. Never commit this file to Git.

# Shared voucher PIN encryption key (generated locally; keep stable forever)
TOMFMC_VOUCHER_ENCRYPTION_KEY=$VOUCHER_KEY

# HMAC key for privacy-preserving telephone IVR caller throttling
TOMFMC_IVR_HASH_KEY=$IVR_HASH_KEY

# SumUp - obtain private API key and merchant code from SumUp Dashboard
TOMFMC_SUMUP_API_KEY=
TOMFMC_SUMUP_MERCHANT_CODE=
# Public merchant key for Apple Pay / Google Pay (sup_pk_...)
TOMFMC_SUMUP_PUBLIC_KEY=

# PayPal - obtain values from PayPal Developer Dashboard
TOMFMC_PAYPAL_CLIENT_ID=
TOMFMC_PAYPAL_CLIENT_SECRET=
TOMFMC_PAYPAL_MERCHANT_ID=
TOMFMC_PAYPAL_WEBHOOK_ID=
TOMFMC_PAYPAL_ENV=sandbox

# Full HTTPS URL of the installed customer portal module directory
TOMFMC_PORTAL_BASE_URL=
EOF

chmod 600 "$TEMP_FILE"
ln -- "$TEMP_FILE" "$OUTPUT"
rm -f -- "$TEMP_FILE"
TEMP_FILE=""

printf 'Created private payment configuration: %s\n' "$OUTPUT"
printf '%s\n' "Generated file permissions are set to 600."
printf '%s\n' "Fill in provider values from their dashboards, then configure PHP-FPM/Apache and the Asterisk AGI process to load the values they require."
printf '%s\n' "IMPORTANT: Back up the voucher encryption key securely. Never regenerate it after issuing vouchers.
The IVR HMAC key is required for telephone voucher redemption; keep it private and stable."
