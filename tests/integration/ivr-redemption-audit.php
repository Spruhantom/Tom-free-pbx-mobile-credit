<?php
declare(strict_types=1);

/**
 * Read-only verification after a real telephone voucher redemption on staging.
 * Use a dedicated test PAYG account with no concurrent balance activity.
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(64);
}
if (getenv('TOMFMC_IVR_ACCEPTANCE') !== '1') {
    fwrite(STDERR, "Refusing to run without TOMFMC_IVR_ACCEPTANCE=1.\n");
    exit(64);
}
if (!is_file('/etc/freepbx.conf')) {
    fwrite(STDERR, "Run this verifier on the isolated FreePBX staging host.\n");
    exit(69);
}
$options = getopt('', ['account-id:', 'voucher-id:', 'help']);
if (isset($options['help'])) {
    echo "Usage: TOMFMC_IVR_ACCEPTANCE=1 php tests/integration/ivr-redemption-audit.php --account-id=ID --voucher-id=ID\n";
    exit(0);
}
$accountId = filter_var($options['account-id'] ?? null, FILTER_VALIDATE_INT);
$voucherId = filter_var($options['voucher-id'] ?? null, FILTER_VALIDATE_INT);
if (!$accountId || !$voucherId || $accountId < 1 || $voucherId < 1) {
    fwrite(STDERR, "Positive --account-id and --voucher-id are required.\n");
    exit(64);
}

require_once '/etc/freepbx.conf';
$freepbx = \FreePBX::create();
$pdo = $freepbx->Database;
if (!$pdo instanceof PDO) {
    fwrite(STDERR, "FreePBX database connection is unavailable.\n");
    exit(70);
}

$voucherQuery = $pdo->prepare("SELECT id,account_id,amount_pence,status,redeemed_at,redeemed_caller_hash
    FROM tomfmc_topup_vouchers WHERE id=:voucher AND account_id=:account");
$voucherQuery->execute([':voucher' => $voucherId, ':account' => $accountId]);
$voucher = $voucherQuery->fetch(PDO::FETCH_ASSOC);
$ledgerQuery = $pdo->prepare("SELECT id,amount_pence,balance_after_pence FROM tomfmc_ledger
    WHERE idempotency_key=:key AND reference_type='voucher' AND reference_id=:voucher");
$ledgerQuery->execute([':key' => 'topup_voucher:' . $voucherId, ':voucher' => (string)$voucherId]);
$ledgerRows = $ledgerQuery->fetchAll(PDO::FETCH_ASSOC);
$accountQuery = $pdo->prepare('SELECT balance_pence FROM tomfmc_accounts WHERE id=:account');
$accountQuery->execute([':account' => $accountId]);
$currentBalance = $accountQuery->fetchColumn();

$checks = [
    'voucher_belongs_to_account' => is_array($voucher),
    'voucher_redeemed' => is_array($voucher) && $voucher['status'] === 'redeemed' && !empty($voucher['redeemed_at']),
    'caller_hash_stored_not_caller_id' => is_array($voucher) && preg_match('/^[a-f0-9]{64}$/', (string)$voucher['redeemed_caller_hash']) === 1,
    'exactly_one_ledger_entry' => count($ledgerRows) === 1,
    'ledger_amount_matches_voucher' => is_array($voucher) && count($ledgerRows) === 1
        && (int)$ledgerRows[0]['amount_pence'] === (int)$voucher['amount_pence'],
    'dedicated_account_balance_matches_ledger' => $currentBalance !== false && count($ledgerRows) === 1
        && (int)$currentBalance === (int)$ledgerRows[0]['balance_after_pence'],
];
$passed = !in_array(false, $checks, true);
echo json_encode([
    'account_id' => $accountId,
    'voucher_id' => $voucherId,
    'checks' => $checks,
    'ledger_entry_count' => count($ledgerRows),
    'voucher_amount_pence' => is_array($voucher) ? (int)$voucher['amount_pence'] : null,
    'ledger_amount_pence' => count($ledgerRows) === 1 ? (int)$ledgerRows[0]['amount_pence'] : null,
    'current_balance_pence' => $currentBalance === false ? null : (int)$currentBalance,
    'voucher_pin_disclosed' => false,
    'result' => $passed ? 'PASS' : 'FAIL',
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
exit($passed ? 0 : 2);
