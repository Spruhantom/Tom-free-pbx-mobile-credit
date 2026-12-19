<?php
declare(strict_types=1);

/**
 * Static safety regression checks for the IVR/AGI boundary.
 * Real Asterisk logging and recording checks are performed on staging.
 */
$root = dirname(__DIR__, 2);
$agi = file_get_contents($root . '/agi/tomfmc-agi-v2.php');
$dialplan = file_get_contents($root . '/contrib/extensions_custom-tomfmc-topup-ivr.conf');
$service = file_get_contents($root . '/lib/Billing/TopUpVoucherService.php');

$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
};

$assert(is_string($agi) && is_string($dialplan) && is_string($service), 'IVR source files must be readable.');
$assert(str_contains($agi, "echo 'GET VARIABLE ' . $name . \"\\n\";"), 'AGI GET VARIABLE must send a real protocol newline.');
$assert(str_contains($agi, '$set(\'TOMFMC_PIN\', \'\');'), 'AGI must clear the PIN channel variable immediately after reading it.');
$assert(str_contains($agi, "error_log(\$command === 'redeem' ? 'TomFMC AGI redeem failed'"), 'AGI redemption errors must not log exception details.');
$assert(!preg_match('/AGI\\(tomfmc-agi-v2\\.php,redeem,[^)]*TOMFMC_PIN/i', $dialplan), 'PIN must never be passed as an AGI argument.');
$assert(str_contains($dialplan, 'StopMixMonitor()') && str_contains($dialplan, 'StopMonitor()'), 'Local Asterisk recording must stop before PIN entry.');
$assert(strpos($dialplan, 'StopMixMonitor()') < strpos($dialplan, 'Read(TOMFMC_PIN,'), 'Recording stop must occur before PIN collection.');
$assert(str_contains($dialplan, 'agi set debug off'), 'Deployment instructions must disable AGI protocol debugging.');
$assert(str_contains($service, 'GET_LOCK(:lock_name, 5)'), 'Caller throttling must be serialised across concurrent accounts.');
$assert(str_contains($service, 'CALLER_ATTEMPT_LIMIT = 10') && str_contains($service, 'ACCOUNT_ATTEMPT_LIMIT = 5'), 'Account and caller rate limits must both be enforced.');
$assert(str_contains($service, 'TOMFMC_IVR_HASH_KEY must contain at least 32 characters.'), 'Caller identifiers must use a strong HMAC key.');
$assert(str_contains($service, 'ORDER BY id DESC FOR UPDATE'), 'Voucher candidates must be locked for single-use redemption.');
$assert(str_contains($service, "SET status='redeemed'") && str_contains($service, 'topup_voucher:'), 'Voucher consumption and ledger idempotency must be implemented.');

echo "OK: {$checks} IVR security source checks passed\n";
