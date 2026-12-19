<?php
/**
 * Initial database installer for Tom FreePBX Mobile Credit.
 * Tables use InnoDB and integer minor currency units (GBP pence).
 */
if (!defined('FREEPBX_IS_AUTH')) {
    die('No direct script access allowed');
}

$freepbx = \FreePBX::create();
$db = $freepbx->Database;

$statements = [
    "CREATE TABLE IF NOT EXISTS tomfmc_customers (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        display_name VARCHAR(190) NOT NULL,
        email VARCHAR(190) NULL,
        company_name VARCHAR(190) NULL,
        billing_address TEXT NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'active',
        created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL,
        PRIMARY KEY (id),
        KEY idx_tomfmc_customer_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS tomfmc_accounts (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        customer_id BIGINT UNSIGNED NOT NULL,
        account_type VARCHAR(20) NOT NULL,
        currency CHAR(3) NOT NULL DEFAULT 'GBP',
        balance_pence BIGINT NOT NULL DEFAULT 0,
        credit_limit_pence BIGINT NOT NULL DEFAULT 0,
        low_balance_pence BIGINT NOT NULL DEFAULT 500,
        status VARCHAR(20) NOT NULL DEFAULT 'active',
        created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL,
        PRIMARY KEY (id),
        KEY idx_tomfmc_account_customer (customer_id),
        KEY idx_tomfmc_account_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS tomfmc_extensions (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        account_id BIGINT UNSIGNED NOT NULL,
        extension VARCHAR(40) NOT NULL,
        technology VARCHAR(20) NULL,
        created_at DATETIME NOT NULL,
        PRIMARY KEY (id),
        UNIQUE KEY uq_tomfmc_extension (extension),
        KEY idx_tomfmc_extension_account (account_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS tomfmc_plans (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        plan_code VARCHAR(64) NOT NULL,
        plan_name VARCHAR(190) NOT NULL,
        plan_type VARCHAR(24) NOT NULL,
        version INT UNSIGNED NOT NULL DEFAULT 1,
        price_pence BIGINT UNSIGNED NOT NULL DEFAULT 0,
        billing_interval VARCHAR(20) NOT NULL DEFAULT 'monthly',
        included_minutes INT UNSIGNED NULL,
        included_destinations TEXT NULL,
        unlimited_destinations TEXT NULL,
        overage_rate_pence_per_minute BIGINT UNSIGNED NULL,
        billing_increment_seconds SMALLINT UNSIGNED NOT NULL DEFAULT 60,
        connection_fee_pence BIGINT UNSIGNED NOT NULL DEFAULT 0,
        status VARCHAR(20) NOT NULL DEFAULT 'draft',
        created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL,
        PRIMARY KEY (id),
        UNIQUE KEY uq_tomfmc_plan_version (plan_code, version),
        KEY idx_tomfmc_plan_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS tomfmc_subscriptions (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        account_id BIGINT UNSIGNED NOT NULL,
        plan_id BIGINT UNSIGNED NOT NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'pending',
        period_start DATE NOT NULL,
        period_end DATE NOT NULL,
        next_billing_date DATE NULL,
        created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL,
        PRIMARY KEY (id),
        KEY idx_tomfmc_subscription_account (account_id),
        KEY idx_tomfmc_subscription_due (status, next_billing_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS tomfmc_payments (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        account_id BIGINT UNSIGNED NOT NULL,
        amount_pence BIGINT UNSIGNED NOT NULL,
        payment_method VARCHAR(24) NOT NULL DEFAULT 'manual',
        status VARCHAR(20) NOT NULL DEFAULT 'pending',
        external_reference VARCHAR(190) NULL,
        administrator_id VARCHAR(190) NULL,
        notes TEXT NULL,
        approved_at DATETIME NULL,
        created_at DATETIME NOT NULL,
        PRIMARY KEY (id),
        KEY idx_tomfmc_payment_account (account_id),
        KEY idx_tomfmc_payment_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS tomfmc_ledger (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        account_id BIGINT UNSIGNED NOT NULL,
        entry_type VARCHAR(24) NOT NULL,
        amount_pence BIGINT NOT NULL,
        balance_after_pence BIGINT NOT NULL,
        reference_type VARCHAR(32) NOT NULL,
        reference_id VARCHAR(100) NOT NULL,
        idempotency_key VARCHAR(190) NOT NULL,
        description VARCHAR(255) NOT NULL,
        created_at DATETIME NOT NULL,
        PRIMARY KEY (id),
        UNIQUE KEY uq_tomfmc_ledger_idempotency (idempotency_key),
        KEY idx_tomfmc_ledger_account_time (account_id, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS tomfmc_allowance_usage (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        subscription_id BIGINT UNSIGNED NOT NULL,
        destination_class VARCHAR(40) NOT NULL,
        period_start DATE NOT NULL,
        period_end DATE NOT NULL,
        used_seconds BIGINT UNSIGNED NOT NULL DEFAULT 0,
        PRIMARY KEY (id),
        UNIQUE KEY uq_tomfmc_allowance (subscription_id, destination_class, period_start, period_end)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS tomfmc_call_usage (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        account_id BIGINT UNSIGNED NOT NULL,
        subscription_id BIGINT UNSIGNED NULL,
        uniqueid VARCHAR(150) NOT NULL,
        linkedid VARCHAR(150) NULL,
        source_extension VARCHAR(40) NOT NULL,
        destination VARCHAR(80) NOT NULL,
        destination_class VARCHAR(40) NOT NULL,
        answered_seconds INT UNSIGNED NOT NULL DEFAULT 0,
        charge_pence BIGINT UNSIGNED NOT NULL DEFAULT 0,
        rating_status VARCHAR(20) NOT NULL DEFAULT 'unrated',
        started_at DATETIME NULL,
        rated_at DATETIME NULL,
        PRIMARY KEY (id),
        UNIQUE KEY uq_tomfmc_call_uniqueid (uniqueid),
        KEY idx_tomfmc_call_account_time (account_id, started_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS tomfmc_invoices (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        invoice_number VARCHAR(40) NOT NULL,
        account_id BIGINT UNSIGNED NOT NULL,
        subscription_id BIGINT UNSIGNED NULL,
        invoice_type VARCHAR(20) NOT NULL DEFAULT 'subscription',
        period_start DATE NULL,
        period_end DATE NULL,
        subtotal_pence BIGINT UNSIGNED NOT NULL DEFAULT 0,
        tax_rate_basis_points INT UNSIGNED NULL,
        tax_pence BIGINT UNSIGNED NULL,
        total_pence BIGINT UNSIGNED NOT NULL DEFAULT 0,
        status VARCHAR(20) NOT NULL DEFAULT 'draft',
        issued_at DATETIME NULL,
        due_at DATE NULL,
        paid_at DATETIME NULL,
        payment_reference VARCHAR(190) NULL,
        created_at DATETIME NOT NULL,
        PRIMARY KEY (id),
        UNIQUE KEY uq_tomfmc_invoice_number (invoice_number),
        KEY idx_tomfmc_invoice_account (account_id, created_at),
        KEY idx_tomfmc_invoice_subscription_period (subscription_id, period_start, period_end)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS tomfmc_invoice_lines (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        invoice_id BIGINT UNSIGNED NOT NULL,
        description VARCHAR(255) NOT NULL,
        quantity INT UNSIGNED NOT NULL DEFAULT 1,
        unit_amount_pence BIGINT NOT NULL,
        line_total_pence BIGINT NOT NULL,
        PRIMARY KEY (id),
        KEY idx_tomfmc_invoice_line_invoice (invoice_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS tomfmc_schema_version (
        version INT UNSIGNED NOT NULL,
        installed_at DATETIME NOT NULL,
        PRIMARY KEY (version)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS tomfmc_portal_users (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, account_id BIGINT UNSIGNED NOT NULL,
        email VARCHAR(190) NOT NULL, password_hash VARCHAR(255) NOT NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'active', created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
        PRIMARY KEY (id), UNIQUE KEY uq_tomfmc_portal_email (email), UNIQUE KEY uq_tomfmc_portal_account (account_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS tomfmc_portal_sessions (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, user_id BIGINT UNSIGNED NOT NULL,
        token_hash CHAR(64) NOT NULL, expires_at DATETIME NOT NULL, ip_address VARCHAR(45) NULL,
        user_agent VARCHAR(255) NULL, created_at DATETIME NOT NULL,
        PRIMARY KEY (id), UNIQUE KEY uq_tomfmc_portal_token (token_hash), KEY idx_tomfmc_portal_session_expiry (expires_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS tomfmc_portal_login_attempts (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, email_hash CHAR(64) NOT NULL,
        ip_hash CHAR(64) NOT NULL, successful TINYINT(1) NOT NULL DEFAULT 0, created_at DATETIME NOT NULL,
        PRIMARY KEY (id), KEY idx_tomfmc_login_email_time (email_hash,created_at), KEY idx_tomfmc_login_ip_time (ip_hash,created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS tomfmc_rates (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, prefix VARCHAR(16) NOT NULL,
        destination_class VARCHAR(40) NOT NULL, rate_pence_per_minute BIGINT UNSIGNED NOT NULL,
        connection_fee_pence BIGINT UNSIGNED NOT NULL DEFAULT 0, billing_increment_seconds SMALLINT UNSIGNED NOT NULL DEFAULT 60,
        effective_from DATE NOT NULL DEFAULT '1970-01-01', effective_until DATE NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'active', created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
        PRIMARY KEY (id), UNIQUE KEY uq_tomfmc_rate_prefix (prefix), KEY idx_tomfmc_rate_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS tomfmc_call_reservations (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, uniqueid VARCHAR(150) NOT NULL,
        account_id BIGINT UNSIGNED NOT NULL, subscription_id BIGINT UNSIGNED NULL, billing_type VARCHAR(20) NOT NULL DEFAULT 'payg',
        source_extension VARCHAR(40) NOT NULL, destination VARCHAR(80) NOT NULL, destination_class VARCHAR(40) NOT NULL,
        max_duration_seconds INT UNSIGNED NOT NULL, reserved_seconds INT UNSIGNED NOT NULL DEFAULT 0,
        reserved_pence BIGINT UNSIGNED NOT NULL DEFAULT 0, rate_pence_per_minute BIGINT UNSIGNED NOT NULL DEFAULT 0,
        connection_fee_pence BIGINT UNSIGNED NOT NULL DEFAULT 0, billing_increment_seconds SMALLINT UNSIGNED NOT NULL DEFAULT 60,
        allowance_period_start DATE NULL, allowance_period_end DATE NULL, state VARCHAR(20) NOT NULL DEFAULT 'authorised',
        expires_at DATETIME NOT NULL, actual_seconds INT UNSIGNED NULL, actual_pence BIGINT UNSIGNED NULL,
        created_at DATETIME NOT NULL, settled_at DATETIME NULL,
        PRIMARY KEY (id), UNIQUE KEY uq_tomfmc_reservation_uid (uniqueid),
        KEY idx_tomfmc_reservation_state_expiry (state,expires_at), KEY idx_tomfmc_reservation_account (account_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS tomfmc_reminder_log (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, event_key VARCHAR(190) NOT NULL,
        account_id BIGINT UNSIGNED NOT NULL, invoice_id BIGINT UNSIGNED NULL,
        reminder_type VARCHAR(40) NOT NULL, sent_at DATETIME NOT NULL,
        PRIMARY KEY (id), UNIQUE KEY uq_tomfmc_reminder_event (event_key), KEY idx_tomfmc_reminder_account (account_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

    "CREATE TABLE IF NOT EXISTS tomfmc_topup_vouchers (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        account_id BIGINT UNSIGNED NOT NULL,
        amount_pence BIGINT UNSIGNED NOT NULL,
        pin_hash VARCHAR(255) NOT NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'issued',
        created_by VARCHAR(190) NOT NULL,
        expires_at DATETIME NULL,
        redeemed_at DATETIME NULL,
        redeemed_caller_hash CHAR(64) NULL,
        created_at DATETIME NOT NULL,
        PRIMARY KEY (id),
        KEY idx_tomfmc_voucher_account_status (account_id,status),
        KEY idx_tomfmc_voucher_expiry (expires_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS tomfmc_topup_attempts (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        account_id BIGINT UNSIGNED NOT NULL,
        caller_hash CHAR(64) NULL,
        successful TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL,
        PRIMARY KEY (id),
        KEY idx_tomfmc_topup_attempt_account_time (account_id,created_at),
        KEY idx_tomfmc_topup_attempt_caller_time (caller_hash,created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS tomfmc_overage_usage (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        subscription_id BIGINT UNSIGNED NOT NULL,
        period_start DATE NOT NULL,
        period_end DATE NOT NULL,
        reserved_pence BIGINT UNSIGNED NOT NULL DEFAULT 0,
        charged_pence BIGINT UNSIGNED NOT NULL DEFAULT 0,
        PRIMARY KEY (id),
        UNIQUE KEY uq_tomfmc_overage_period (subscription_id,period_start,period_end)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS tomfmc_sumup_orders (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        account_id BIGINT UNSIGNED NOT NULL,
        checkout_reference VARCHAR(64) NOT NULL,
        checkout_id VARCHAR(100) NULL,
        checkout_url VARCHAR(500) NULL,
        amount_pence BIGINT UNSIGNED NOT NULL,
        currency CHAR(3) NOT NULL DEFAULT 'GBP',
        status VARCHAR(20) NOT NULL DEFAULT 'creating',
        voucher_id BIGINT UNSIGNED NULL,
        pin_ciphertext TEXT NULL,
        paid_at DATETIME NULL,
        created_at DATETIME NOT NULL,
        PRIMARY KEY (id),
        UNIQUE KEY uq_tomfmc_sumup_reference (checkout_reference),
        UNIQUE KEY uq_tomfmc_sumup_checkout (checkout_id),
        KEY idx_tomfmc_sumup_account (account_id,created_at),
        KEY idx_tomfmc_sumup_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS tomfmc_paypal_orders (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        account_id BIGINT UNSIGNED NOT NULL,
        checkout_reference VARCHAR(64) NOT NULL,
        paypal_order_id VARCHAR(80) NULL,
        amount_pence BIGINT UNSIGNED NOT NULL,
        currency CHAR(3) NOT NULL DEFAULT 'GBP',
        status VARCHAR(20) NOT NULL DEFAULT 'creating',
        voucher_id BIGINT UNSIGNED NULL,
        pin_ciphertext TEXT NULL,
        paid_at DATETIME NULL,
        created_at DATETIME NOT NULL,
        PRIMARY KEY (id),
        UNIQUE KEY uq_tomfmc_paypal_reference (checkout_reference),
        UNIQUE KEY uq_tomfmc_paypal_order (paypal_order_id),
        KEY idx_tomfmc_paypal_account (account_id,created_at),
        KEY idx_tomfmc_paypal_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS tomfmc_audit (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        administrator_id VARCHAR(190) NOT NULL,
        action VARCHAR(80) NOT NULL,
        entity_type VARCHAR(40) NOT NULL,
        entity_id VARCHAR(100) NOT NULL,
        details TEXT NULL,
        created_at DATETIME NOT NULL,
        PRIMARY KEY (id),
        KEY idx_tomfmc_audit_entity (entity_type, entity_id),
        KEY idx_tomfmc_audit_time (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
];

foreach ($statements as $statement) {
    $db->exec($statement);
}

// Upgrade older installations without dropping customer billing data.
$customerColumns = $db->query("SHOW COLUMNS FROM tomfmc_customers")->fetchAll(\PDO::FETCH_COLUMN, 0);
if (!in_array('company_name', $customerColumns, true)) {
    $db->exec("ALTER TABLE tomfmc_customers ADD COLUMN company_name VARCHAR(190) NULL AFTER email");
}
if (!in_array('billing_address', $customerColumns, true)) {
    $db->exec("ALTER TABLE tomfmc_customers ADD COLUMN billing_address TEXT NULL AFTER company_name");
}
$reservationColumns = $db->query("SHOW COLUMNS FROM tomfmc_call_reservations")->fetchAll(\PDO::FETCH_COLUMN, 0);
$reservationMigrations = [
    'billing_type' => "ALTER TABLE tomfmc_call_reservations ADD COLUMN billing_type VARCHAR(20) NOT NULL DEFAULT 'payg' AFTER subscription_id",
    'rate_pence_per_minute' => "ALTER TABLE tomfmc_call_reservations ADD COLUMN rate_pence_per_minute BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER reserved_pence",
    'connection_fee_pence' => "ALTER TABLE tomfmc_call_reservations ADD COLUMN connection_fee_pence BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER rate_pence_per_minute",
    'billing_increment_seconds' => "ALTER TABLE tomfmc_call_reservations ADD COLUMN billing_increment_seconds SMALLINT UNSIGNED NOT NULL DEFAULT 60 AFTER connection_fee_pence",
    'allowance_period_start' => "ALTER TABLE tomfmc_call_reservations ADD COLUMN allowance_period_start DATE NULL AFTER billing_increment_seconds",
    'allowance_period_end' => "ALTER TABLE tomfmc_call_reservations ADD COLUMN allowance_period_end DATE NULL AFTER allowance_period_start",
];
foreach ($reservationMigrations as $column => $sql) {
    if (!in_array($column, $reservationColumns, true)) $db->exec($sql);
}
$accountColumns = $db->query("SHOW COLUMNS FROM tomfmc_accounts")->fetchAll(\PDO::FETCH_COLUMN, 0);
if (!in_array('overage_limit_pence', $accountColumns, true)) {
    $db->exec("ALTER TABLE tomfmc_accounts ADD COLUMN overage_limit_pence BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER credit_limit_pence");
}
$reservationColumns = $db->query("SHOW COLUMNS FROM tomfmc_call_reservations")->fetchAll(\PDO::FETCH_COLUMN, 0);
if (!in_array('overage_reserved_pence', $reservationColumns, true)) {
    $db->exec("ALTER TABLE tomfmc_call_reservations ADD COLUMN overage_reserved_pence BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER reserved_pence");
}
$topupAttemptColumns = $db->query("SHOW COLUMNS FROM tomfmc_topup_attempts")->fetchAll(\PDO::FETCH_ASSOC);
foreach ($topupAttemptColumns as $column) {
    if ($column['Field'] === 'caller_hash' && strtoupper((string)$column['Null']) !== 'YES') {
        $db->exec("ALTER TABLE tomfmc_topup_attempts MODIFY caller_hash CHAR(64) NULL");
        break;
    }
}
$rateColumns = $db->query("SHOW COLUMNS FROM tomfmc_rates")->fetchAll(\PDO::FETCH_COLUMN, 0);
if (!in_array('effective_from', $rateColumns, true)) $db->exec("ALTER TABLE tomfmc_rates ADD COLUMN effective_from DATE NOT NULL DEFAULT '1970-01-01' AFTER billing_increment_seconds");
if (!in_array('effective_until', $rateColumns, true)) $db->exec("ALTER TABLE tomfmc_rates ADD COLUMN effective_until DATE NULL AFTER effective_from");
$rateIndexes = $db->query("SHOW INDEX FROM tomfmc_rates")->fetchAll(\PDO::FETCH_ASSOC);
$hasLegacyRateIndex = false; $hasVersionedRateIndex = false;
foreach ($rateIndexes as $index) {
    if ($index['Key_name'] === 'uq_tomfmc_rate_prefix') $hasLegacyRateIndex = true;
    if ($index['Key_name'] === 'uq_tomfmc_rate_version') $hasVersionedRateIndex = true;
}
if ($hasLegacyRateIndex) $db->exec("ALTER TABLE tomfmc_rates DROP INDEX uq_tomfmc_rate_prefix");
if (!$hasVersionedRateIndex) $db->exec("ALTER TABLE tomfmc_rates ADD UNIQUE KEY uq_tomfmc_rate_version (prefix,effective_from)");

$invoiceColumns = $db->query("SHOW COLUMNS FROM tomfmc_invoices")->fetchAll(\PDO::FETCH_COLUMN, 0);
if (!in_array('invoice_type', $invoiceColumns, true)) {
    $db->exec("ALTER TABLE tomfmc_invoices ADD COLUMN invoice_type VARCHAR(20) NOT NULL DEFAULT 'subscription' AFTER subscription_id");
}
$db->exec("INSERT INTO tomfmc_schema_version (version, installed_at) VALUES (9, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE installed_at = VALUES(installed_at)");

if (function_exists('out')) {
    out(_('Tom FreePBX Mobile Credit database tables installed.'));
}
