<?php
declare(strict_types=1);

/**
 * Opt-in end-to-end sandbox runner for SumUp Hosted Checkout and PayPal.
 *
 * This script creates a real provider sandbox checkout against a dedicated
 * staging PAYG account. It never accepts live mode and never prints voucher
 * PINs or provider credentials.
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(64);
}
if (getenv('TOMFMC_ACCEPTANCE_SANDBOX') !== '1') {
    fwrite(STDERR, "Refusing to run: set TOMFMC_ACCEPTANCE_SANDBOX=1 only on a staging PBX with sandbox credentials.\n");
    exit(64);
}
if (!is_file('/etc/freepbx.conf')) {
    fwrite(STDERR, "FreePBX bootstrap not found. Run this on the isolated FreePBX 17 staging host.\n");
    exit(69);
}

require_once '/etc/freepbx.conf';
$moduleRoot = getenv('TOMFMC_MODULE_PATH') ?: '/var/www/html/admin/modules/tomfreepbxmobilecredit';
require_once $moduleRoot . '/lib/bootstrap.php';

$options = getopt('', ['provider:', 'user-id:', 'amount-pence:', 'verify:', 'help']);
if (isset($options['help']) || $argc < 2) {
    echo "Usage:\n";
    echo "  TOMFMC_ACCEPTANCE_SANDBOX=1 php tests/integration/payment-sandbox.php --provider=sumup --user-id=PORTAL_USER_ID --amount-pence=100\n";
    echo "  TOMFMC_ACCEPTANCE_SANDBOX=1 php tests/integration/payment-sandbox.php --provider=paypal --user-id=PORTAL_USER_ID --amount-pence=100\n";
    echo "  TOMFMC_ACCEPTANCE_SANDBOX=1 php tests/integration/payment-sandbox.php --provider=sumup --user-id=PORTAL_USER_ID --verify=ORDER_ID\n";
    echo "  TOMFMC_ACCEPTANCE_SANDBOX=1 php tests/integration/payment-sandbox.php --provider=paypal --user-id=PORTAL_USER_ID --verify=ORDER_ID\n";
    exit(0);
}

$provider = strtolower((string)($options['provider'] ?? ''));
$userId = filter_var($options['user-id'] ?? null, FILTER_VALIDATE_INT);
if (!in_array($provider, ['sumup', 'paypal'], true) || $userId === false || $userId === null || $userId < 1) {
    fwrite(STDERR, "A valid --provider and positive --user-id are required.\n");
    exit(64);
}
if ($provider === 'paypal' && strtolower((string)getenv('TOMFMC_PAYPAL_ENV')) !== 'sandbox') {
    fwrite(STDERR, "PayPal acceptance tests require TOMFMC_PAYPAL_ENV=sandbox.\n");
    exit(64);
}
if ($provider === 'sumup' && (trim((string)getenv('TOMFMC_SUMUP_API_KEY')) === '' || trim((string)getenv('TOMFMC_SUMUP_MERCHANT_CODE')) === '')) {
    fwrite(STDERR, "SumUp sandbox API key and merchant code are required.\n");
    exit(64);
}

$freepbx = \FreePBX::create();
$pdo = $freepbx->Database;
if (!$pdo instanceof PDO) {
    fwrite(STDERR, "FreePBX did not provide a PDO database connection.\n");
    exit(70);
}

$accountQuery = $pdo->prepare("SELECT a.id FROM tomfmc_portal_users u
    JOIN tomfmc_accounts a ON a.id=u.account_id
    WHERE u.id=:user AND u.status='active' AND a.status='active' AND a.account_type='payg'");
$accountQuery->execute([':user' => $userId]);
$accountId = (int)$accountQuery->fetchColumn();
if ($accountId < 1) {
    fwrite(STDERR, "The portal user must belong to an active staging PAYG account.\n");
    exit(65);
}

$portalBaseUrl = trim((string)getenv('TOMFMC_PORTAL_BASE_URL'));
if (!preg_match('~^https://[a-z0-9.-]+(?::[0-9]+)?(?:/[^?#]*)?$~i', $portalBaseUrl)) {
    fwrite(STDERR, "TOMFMC_PORTAL_BASE_URL must be the HTTPS module base URL.\n");
    exit(64);
}

if (isset($options['verify'])) {
    $orderId = filter_var($options['verify'], FILTER_VALIDATE_INT);
    if ($orderId === false || $orderId === null || $orderId < 1) {
        fwrite(STDERR, "--verify must be a positive order ID.\n");
        exit(64);
    }
    if ($provider === 'sumup') {
        $query = $pdo->prepare("SELECT id,checkout_id,status,account_id FROM tomfmc_sumup_orders WHERE id=:id");
    } else {
        $query = $pdo->prepare("SELECT id,paypal_order_id,status,account_id FROM tomfmc_paypal_orders WHERE id=:id");
    }
    $query->execute([':id' => $orderId]);
    $order = $query->fetch(PDO::FETCH_ASSOC);
    if (!$order || (int)$order['account_id'] !== $accountId) {
        fwrite(STDERR, "Order not found for this staging PAYG account.\n");
        exit(65);
    }

    if ($provider === 'sumup') {
        $service = new \TomFMC\Billing\SumUpCheckoutService($pdo);
        $verified = $service->verifyAndFulfil((string)$order['checkout_id']);
    } else {
        $service = new \TomFMC\Billing\PayPalCheckoutService($pdo);
        $verified = $service->captureForCustomer((int)$userId, (string)$order['paypal_order_id']);
    }
    $query->execute([':id' => $orderId]);
    $updated = $query->fetch(PDO::FETCH_ASSOC);
    echo json_encode([
        'provider' => $provider,
        'order_id' => $orderId,
        'verified_and_fulfilled' => $verified,
        'status' => $updated['status'] ?? 'missing',
        'voucher_issued' => ($updated['status'] ?? '') === 'paid',
        'pin_disclosed' => false,
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
    exit(($updated['status'] ?? '') === 'paid' ? 0 : 2);
}

$amountPence = filter_var($options['amount-pence'] ?? null, FILTER_VALIDATE_INT);
if ($amountPence === false || $amountPence === null || $amountPence < 100 || $amountPence > 50000) {
    fwrite(STDERR, "--amount-pence must be between 100 and 50000.\n");
    exit(64);
}

if ($provider === 'sumup') {
    $service = new \TomFMC\Billing\SumUpCheckoutService($pdo);
    $approvalUrl = $service->createForCustomer((int)$userId, $amountPence, $portalBaseUrl);
    $query = $pdo->prepare('SELECT id,checkout_id,status FROM tomfmc_sumup_orders WHERE account_id=:account ORDER BY id DESC LIMIT 1');
} else {
    $service = new \TomFMC\Billing\PayPalCheckoutService($pdo);
    $approvalUrl = $service->createForCustomer((int)$userId, $amountPence, $portalBaseUrl);
    $query = $pdo->prepare('SELECT id,paypal_order_id,status FROM tomfmc_paypal_orders WHERE account_id=:account ORDER BY id DESC LIMIT 1');
}
$query->execute([':account' => $accountId]);
$order = $query->fetch(PDO::FETCH_ASSOC);
if (!$order) {
    fwrite(STDERR, "Provider checkout was created but its local order could not be retrieved.\n");
    exit(70);
}
echo json_encode([
    'provider' => $provider,
    'order_id' => (int)$order['id'],
    'provider_order_id' => $order['checkout_id'] ?? $order['paypal_order_id'] ?? null,
    'status' => $order['status'],
    'amount_pence' => $amountPence,
    'approval_url' => $approvalUrl,
    'next_step' => 'Complete payment in the provider sandbox, then run this script with --verify=' . (int)$order['id'] . '.',
    'pin_disclosed' => false,
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
