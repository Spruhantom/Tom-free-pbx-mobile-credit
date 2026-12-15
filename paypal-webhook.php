<?php
declare(strict_types=1);

/**
 * PayPal Orders webhook. A notification is never payment authority by itself:
 * verify its signature with PayPal, then retrieve the order from PayPal.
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
    if (!is_array($event)) { http_response_code(400); exit; }
    $headers = function_exists('getallheaders') ? getallheaders() : [];
    foreach ($_SERVER as $key => $value) {
        if (str_starts_with($key, 'HTTP_PAYPAL_')) {
            $headers['paypal-' . strtolower(str_replace('_', '-', substr($key, 12)))] = (string)$value;
        }
    }
    $freepbx = \FreePBX::create();
    $service = new \TomFMC\Billing\PayPalCheckoutService($freepbx->Database);
    if (!$service->verifyWebhook(is_array($headers) ? $headers : [], $event)) {
        http_response_code(400);
        exit;
    }
    if (($event['event_type'] ?? '') !== 'PAYMENT.CAPTURE.COMPLETED') {
        http_response_code(204);
        exit;
    }
    $orderId = (string)($event['resource']['supplementary_data']['related_ids']['order_id'] ?? '');
    if ($orderId !== '') $service->verifyAndFulfilOrder($orderId);
    http_response_code(204);
} catch (\Throwable $e) {
    error_log('TomFMC PayPal webhook processing failed: ' . get_class($e));
    http_response_code(503);
}
