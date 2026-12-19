<?php
declare(strict_types=1);

require_once __DIR__ . '/../lib/Billing/Money.php';
require_once __DIR__ . '/../lib/Billing/PlanValidator.php';
require_once __DIR__ . '/../lib/Billing/ManualPaymentPolicy.php';
require_once __DIR__ . '/../lib/Billing/SimplePdf.php';
require_once __DIR__ . '/../lib/Billing/CallRating.php';
require_once __DIR__ . '/../lib/Billing/CallAuthorizationService.php';
require_once __DIR__ . '/../lib/Billing/TopUpVoucherService.php';
require_once __DIR__ . '/../lib/Billing/SumUpCheckoutService.php';
require_once __DIR__ . '/../lib/Billing/PayPalCheckoutService.php';

use TomFMC\Billing\Money;
use TomFMC\Billing\PlanValidator;
use TomFMC\Billing\ManualPaymentPolicy;
use TomFMC\Billing\SimplePdf;
use TomFMC\Billing\CallRating;
use TomFMC\Billing\CallAuthorizationService;
use TomFMC\Billing\TopUpVoucherService;
use TomFMC\Billing\SumUpCheckoutService;
use TomFMC\Billing\PayPalCheckoutService;

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$assert(Money::poundsToPence('19.99') === 1999, 'GBP conversion failed');
$assert(Money::poundsToPence('5') === 500, 'Whole-pound conversion failed');
$assert(Money::formatPence(2505) === '£25.05', 'GBP formatting failed');

$bundle = PlanValidator::validate([
    'plan_type' => 'minute_bundle',
    'price_pence' => 1999,
    'included_minutes' => 500,
    'included_destinations' => ['uk_landline', 'uk_mobile'],
]);
$assert($bundle['included_minutes'] === 500, 'Minute allowance validation failed');
CallAuthorizationService::validateEffectiveDates('2027-01-01', null);
CallAuthorizationService::validateEffectiveDates('2027-01-01', '2027-01-31');
$badTariffDate = false;
try { CallAuthorizationService::validateEffectiveDates('2027-02-30', null); } catch (DomainException $e) { $badTariffDate = true; }
$assert($badTariffDate, 'Impossible tariff date must be rejected');
$reversedTariffPeriod = false;
try { CallAuthorizationService::validateEffectiveDates('2027-02-01', '2027-01-31'); } catch (DomainException $e) { $reversedTariffPeriod = true; }
$assert($reversedTariffPeriod, 'Tariff end date before start date must be rejected');

$overagePlan = PlanValidator::validate([
    'plan_type' => 'minute_bundle',
    'price_pence' => 1999,
    'included_minutes' => 500,
    'included_destinations' => ['uk_landline'],
    'overage_rate_pence_per_minute' => 12,
    'connection_fee_pence' => 3,
]);
$assert($overagePlan['overage_rate_pence_per_minute'] === 12, 'Contract overage rate validation failed');
$assert($overagePlan['connection_fee_pence'] === 3, 'Contract overage connection fee validation failed');

$overageRejected = false;
try {
    PlanValidator::validate([
        'plan_type' => 'minute_bundle',
        'price_pence' => 1999,
        'included_minutes' => 500,
        'included_destinations' => ['uk_landline'],
        'overage_rate_pence_per_minute' => 100001,
    ]);
} catch (InvalidArgumentException $exception) {
    $overageRejected = true;
}
$assert($overageRejected, 'Unreasonably high contract overage rate must be rejected');

$unlimited = PlanValidator::validate([
    'plan_type' => 'unlimited',
    'price_pence' => 2999,
    'included_destinations' => ['uk_landline'],
]);
$assert($unlimited['included_minutes'] === null, 'Unlimited plan must not use a minute cap');

$invalidRejected = false;
try {
    PlanValidator::validate([
        'plan_type' => 'unlimited',
        'price_pence' => 2999,
        'included_destinations' => [],
    ]);
} catch (InvalidArgumentException $exception) {
    $invalidRejected = true;
}
$assert($invalidRejected, 'Unlimited plan without destination scope must be rejected');

$assert(ManualPaymentPolicy::mayCreditBalance('approved'), 'Approved manual payment should be creditable');
$assert(!ManualPaymentPolicy::mayCreditBalance('pending'), 'Pending manual payment must not credit balance');
$assert(!ManualPaymentPolicy::mayCreditBalance('rejected'), 'Rejected manual payment must not credit balance');

$transitionRejected = false;
try {
    ManualPaymentPolicy::assertTransition('approved', 'pending');
} catch (DomainException $exception) {
    $transitionRejected = true;
}
$assert($transitionRejected, 'Approved payment must be immutable');

$assert(CallRating::roundedSeconds(61, 60) === 120, 'Call billing increment rounding failed');
$assert(CallRating::chargePence(61, 8, 2, 60) === 18, 'Call tariff calculation failed');
$assert(CallRating::chargePence(0, 8, 2, 60) === 0, 'Unanswered call must not incur a connection fee');

$pdf = SimplePdf::render('Test invoice', ['Invoice #1', 'Total: GBP 12.34']);
$assert(str_starts_with($pdf, '%PDF-1.4'), 'PDF header missing');
$assert(str_ends_with($pdf, '%%EOF'), 'PDF trailer missing');


/** Run a CLI command without a shell so argument handling is tested literally. */
$runCli = static function (array $arguments): array {
    $command = array_merge([PHP_BINARY, __DIR__ . '/../bin/tomfmc-reconcile.php'], $arguments);
    $pipes = [];
    $process = proc_open($command, [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to start reconciliation CLI smoke test.');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return ['exit' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
};

$help = $runCli(['--help']);
$assert($help['exit'] === 0, 'Reconciliation CLI help should exit successfully');
$assert(str_contains($help['stdout'], 'Usage: php bin/tomfmc-reconcile.php'), 'Reconciliation CLI help text missing');
$assert(str_contains($help['stdout'], 'Read-only report'), 'Reconciliation CLI must advertise read-only behaviour');

foreach (['--limit=0', '--limit=1001', '--limit=not-a-number'] as $invalidLimit) {
    $invalid = $runCli([$invalidLimit]);
    $assert($invalid['exit'] === 64, 'Invalid reconciliation CLI limit must exit with usage status');
    $assert(str_contains($invalid['stderr'], 'between 1 and 1000'), 'Invalid limit must explain the accepted range');
}


$assert((new ReflectionMethod(SumUpCheckoutService::class, 'validateAmountPence'))->isStatic(), 'SumUp amount validation must be independently testable');
SumUpCheckoutService::validateAmountPence(100);
SumUpCheckoutService::validateAmountPence(50000);
foreach ([0, 99, 50001] as $invalidOnlineTopup) {
    $rejected = false;
    try { SumUpCheckoutService::validateAmountPence($invalidOnlineTopup); }
    catch (DomainException $exception) { $rejected = true; }
    $assert($rejected, 'SumUp top-up amount outside £1–£500 must be rejected');
}

$assert(method_exists(SumUpCheckoutService::class, 'createWalletCheckoutForCustomer'), 'SumUp wallet checkout creation must be available');
$assert(method_exists(SumUpCheckoutService::class, 'verifyAndFulfilForCustomer'), 'SumUp wallet confirmation must enforce customer ownership');

$assert((new ReflectionMethod(PayPalCheckoutService::class, 'validateAmountPence'))->isStatic(), 'PayPal amount validation must be independently testable');
PayPalCheckoutService::validateAmountPence(100);
PayPalCheckoutService::validateAmountPence(50000);
foreach ([0, 99, 50001] as $invalidPayPalTopup) {
    $rejected = false;
    try { PayPalCheckoutService::validateAmountPence($invalidPayPalTopup); }
    catch (DomainException $exception) { $rejected = true; }
    $assert($rejected, 'PayPal top-up amount outside £1–£500 must be rejected');
}

$pin = TopUpVoucherService::generatePin();
$assert((bool)preg_match('/^\\d{12}$/', $pin), 'Top-up PIN must contain exactly 12 digits');
$assert(TopUpVoucherService::generatePin() !== TopUpVoucherService::generatePin(), 'Top-up PIN generator should produce independent values');

$assert(TopUpVoucherService::isValidPin('012345678901'), 'A 12-digit PIN including a leading zero must be accepted');
$assert(!TopUpVoucherService::isValidPin('12345678901'), 'An 11-digit PIN must be rejected');
$assert(!TopUpVoucherService::isValidPin('1234567890123'), 'A 13-digit PIN must be rejected');
$assert(!TopUpVoucherService::isValidPin('12345678901A'), 'A non-numeric PIN must be rejected');

$callerSecret = str_repeat('k', 32);
$callerHash = TopUpVoucherService::callerHash('+44 (0)20 1234 5678', $callerSecret);
$assert(strlen($callerHash) === 64 && ctype_xdigit($callerHash), 'Caller rate-limit identity must be a SHA-256 HMAC');
$assert($callerHash === TopUpVoucherService::callerHash('+4402012345678', $callerSecret), 'Caller number normalisation must be stable');
$assert($callerHash !== TopUpVoucherService::callerHash('+4402012345678', str_repeat('z', 32)), 'Caller hashes must be keyed');
$assert(!str_contains($callerHash, '4402012345678'), 'Caller number must not be stored in clear text');
$shortCallerSecretRejected = false;
try { TopUpVoucherService::callerHash('02012345678', 'short'); }
catch (RuntimeException) { $shortCallerSecretRejected = true; }
$assert($shortCallerSecretRejected, 'Caller hashing must reject weak secrets');

echo "OK: {$assertions} assertions passed\n";
