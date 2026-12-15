<?php
declare(strict_types=1);

/**
 * SumUp checkout status callback. This endpoint is not a payment authority:
 * it retrieves the checkout from SumUp and verifies every order attribute.
 */
if (PHP_SAPI === 'cli') { http_response_code(404); exit; }
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Content-Type: text/plain; charset=utf-8');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}

require_once __DIR__ . '/lib/bootstrap.php';
try {
    $raw = file_get_contents('php://input');
    $event = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($event) || ($event['event_type'] ?? '') !== 'CHECKOUT_STATUS_CHANGED' || !is_string($event['id'] ?? null)) {
        http_response_code(204);
        exit;
    }
    $freepbx = \FreePBX::create();
    $service = new \TomFMC\Billing\SumUpCheckoutService($freepbx->Database);
    if (!$service->verifyAndFulfil($event['id'])) {
        // Unknown, pending, mismatched or unsuccessful checkouts are not credited.
        http_response_code(204);
        exit;
    }
    http_response_code(204);
} catch (\Throwable $e) {
    error_log('TomFMC SumUp webhook processing failed: ' . get_class($e));
    http_response_code(503); // Ask SumUp to retry transient failures.
}
