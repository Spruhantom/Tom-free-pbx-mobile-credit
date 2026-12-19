#!/usr/bin/php -q
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { exit(64); }
$env = [];
while (($line = fgets(STDIN)) !== false && trim($line) !== '') {
    if (preg_match('/^(agi_[a-z0-9_]+):\s*(.*)$/', $line, $m)) $env[$m[1]] = $m[2];
}
$args = [];
foreach ($env as $key => $value) {
    if (preg_match('/^agi_arg_(\d+)$/', $key, $m)) $args[(int)$m[1]] = $value;
}
ksort($args);
$command = (string)($args[1] ?? '');

$set = static function (string $name, string $value): void {
    $safe = str_replace(["\r", "\n", '"'], ['', '', ''], $value);
    echo 'SET VARIABLE ' . $name . ' "' . $safe . '"' . "\n";
    fflush(STDOUT);
    fgets(STDIN);
};


$get = static function (string $name): string {
    echo 'GET VARIABLE ' . $name . "\n";
    fflush(STDOUT);
    $response = fgets(STDIN);
    if (!is_string($response) || !preg_match('/^200 result=1 \((.*)\)\s*$/', trim($response), $match)) return '';
    return $match[1];
};

// Emergency calls bypass the billing database entirely.
if ($command === 'authorize' && in_array((string)($args[3] ?? ''), ['999','112'], true)) {
    $set('TOMFMC_AUTHORIZED', '1');
    $set('TOMFMC_EMERGENCY_BYPASS', '1');
    $set('TOMFMC_MAX_DURATION', '0');
    exit(0);
}

try {
    if (!is_file('/etc/freepbx.conf')) throw new RuntimeException('FreePBX bootstrap missing');
    require_once '/etc/freepbx.conf';
    $moduleRoot = getenv('TOMFMC_MODULE_PATH') ?: '/var/www/html/admin/modules/tomfreepbxmobilecredit';
    if (!is_file($moduleRoot . '/lib/bootstrap.php')) throw new RuntimeException('TomFMC module path is not configured');
    require_once $moduleRoot . '/lib/bootstrap.php';
    $freepbx = \FreePBX::create();
    $service = new \TomFMC\Billing\CallAuthorizationService($freepbx->Database);

    if ($command === 'authorize') {
        $extension = (string)($args[2] ?? '');
        $destination = (string)($args[3] ?? '');
        $uniqueId = (string)($args[4] ?? ($env['agi_uniqueid'] ?? ''));
        $max = (int)($args[5] ?? 3600);
        $result = $service->authorize($extension, $destination, $uniqueId, $max);
        $set('TOMFMC_AUTHORIZED', '1');
        $set('TOMFMC_EMERGENCY_BYPASS', '0');
        $set('TOMFMC_MAX_DURATION', (string)$result['max_duration_seconds']);
        exit(0);
    }


    if ($command === 'redeem') {
        $accountValue = $get('TOMFMC_ACCOUNT');
        $pin = $get('TOMFMC_PIN');
        // Clear the channel copy immediately. Never echo, log, or pass the PIN
        // in AGI arguments; only the in-memory service call receives it.
        $set('TOMFMC_PIN', '');
        $caller = $get('TOMFMC_CALLER');
        if (!preg_match('/^\d{1,12}$/D', $accountValue)
            || !\TomFMC\Billing\TopUpVoucherService::isValidPin($pin)) {
            throw new \DomainException('Voucher could not be redeemed.');
        }
        $amount = (new \TomFMC\Billing\TopUpVoucherService($freepbx->Database))->redeem((int)$accountValue, $pin, $caller);
        unset($pin);
        $set('TOMFMC_TOPUP_OK', '1');
        $set('TOMFMC_TOPUP_AMOUNT_PENCE', (string)$amount);
        exit(0);
    }

    if ($command === 'settle') {
        $uniqueId = (string)($args[2] ?? ($env['agi_uniqueid'] ?? ''));
        $seconds = max(0, (int)($args[3] ?? 0));
        $charge = $service->settle($uniqueId, $seconds);
        $set('TOMFMC_SETTLED', '1');
        $set('TOMFMC_CHARGE_PENCE', (string)$charge);
        exit(0);
    }

    throw new RuntimeException('Unknown AGI operation');
} catch (Throwable $e) {
    error_log($command === 'redeem' ? 'TomFMC AGI redeem failed' : 'TomFMC AGI ' . $command . ' failed: ' . $e->getMessage());
    if ($command === 'authorize') {
        $set('TOMFMC_AUTHORIZED', '0');
        $set('TOMFMC_DENIAL_REASON', 'Billing authorisation unavailable');
    } elseif ($command === 'redeem') {
        $set('TOMFMC_TOPUP_OK', '0');
    } else {
        $set('TOMFMC_SETTLED', '0');
    }
    exit(1);
}
