<?php
declare(strict_types=1);

namespace TomFMC\Billing;

use DomainException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * PayPal Orders v2 checkout for PAYG voucher purchases.
 * Fulfilment always follows a server-side order retrieval and capture check.
 */
final class PayPalCheckoutService
{
    public function __construct(private readonly PDO $pdo) {}

    public static function validateAmountPence(int $amountPence): void
    {
        if ($amountPence < 100 || $amountPence > 50000) {
            throw new DomainException('Online top-ups must be between £1.00 and £500.00.');
        }
    }

    public function createForCustomer(int $userId, int $amountPence, string $portalBaseUrl): string
    {
        self::validateAmountPence($amountPence);
        $this->credentials();
        if (!preg_match('~^https://[a-z0-9.-]+(?::[0-9]+)?(?:/[^?#]*)?$~i', $portalBaseUrl)) {
            throw new RuntimeException('The secure customer portal URL is not configured.');
        }

        $accountQ = $this->pdo->prepare("SELECT a.id FROM tomfmc_portal_users u
            JOIN tomfmc_accounts a ON a.id=u.account_id
            WHERE u.id=:user AND u.status='active' AND a.status='active' AND a.account_type='payg'");
        $accountQ->execute([':user' => $userId]);
        $accountId = (int)$accountQ->fetchColumn();
        if ($accountId < 1) throw new DomainException('Online top-ups are only available for active PAYG accounts.');

        $reference = 'TOMFMC-PAYPAL-' . bin2hex(random_bytes(16));
        $insert = $this->pdo->prepare("INSERT INTO tomfmc_paypal_orders
            (account_id, checkout_reference, amount_pence, currency, status, created_at)
            VALUES (:account,:reference,:amount,'GBP','creating',UTC_TIMESTAMP())");
        $insert->execute([':account' => $accountId, ':reference' => $reference, ':amount' => $amountPence]);
        $orderId = (int)$this->pdo->lastInsertId();

        try {
            $payload = [
                'intent' => 'CAPTURE',
                'purchase_units' => [[
                    'reference_id' => $reference,
                    'custom_id' => $reference,
                    'description' => 'Tom FreePBX telephone credit',
                    'amount' => ['currency_code' => 'GBP', 'value' => number_format($amountPence / 100, 2, '.', '')],
                ]],
                'application_context' => [
                    'brand_name' => 'Tom FreePBX Mobile Credit',
                    'user_action' => 'PAY_NOW',
                    'shipping_preference' => 'NO_SHIPPING',
                    'return_url' => rtrim($portalBaseUrl, '/') . '/portal.php?paypal_return=1',
                    'cancel_url' => rtrim($portalBaseUrl, '/') . '/portal.php?paypal_cancel=1',
                ],
            ];
            $response = $this->apiRequest('POST', '/v2/checkout/orders', $payload, $reference);
            $paypalOrderId = (string)($response['id'] ?? '');
            $approvalUrl = '';
            foreach (($response['links'] ?? []) as $link) {
                if (($link['rel'] ?? '') === 'approve' && is_string($link['href'] ?? null)) {
                    $approvalUrl = $link['href'];
                    break;
                }
            }
            if ($paypalOrderId === '' || !preg_match('~^https://www\.(?:sandbox\.)?paypal\.com/checkoutnow\?~i', $approvalUrl)) {
                throw new RuntimeException('PayPal did not return a valid approval URL.');
            }
            $update = $this->pdo->prepare("UPDATE tomfmc_paypal_orders SET paypal_order_id=:paypal,status='pending'
                WHERE id=:id AND status='creating'");
            $update->execute([':paypal' => $paypalOrderId, ':id' => $orderId]);
            if ($update->rowCount() !== 1) throw new RuntimeException('Unable to save the PayPal order.');
            return $approvalUrl;
        } catch (Throwable $e) {
            $fail = $this->pdo->prepare("UPDATE tomfmc_paypal_orders SET status='failed' WHERE id=:id AND status='creating'");
            $fail->execute([':id' => $orderId]);
            throw $e;
        }
    }

    /** Capture only an order belonging to the signed-in customer's account. */
    public function captureForCustomer(int $userId, string $paypalOrderId): bool
    {
        if ($paypalOrderId === '' || strlen($paypalOrderId) > 80) return false;
        $q = $this->pdo->prepare("SELECT o.id,o.paypal_order_id FROM tomfmc_paypal_orders o
            JOIN tomfmc_portal_users u ON u.account_id=o.account_id
            WHERE u.id=:user AND u.status='active' AND o.paypal_order_id=:paypal AND o.status IN ('pending','paid')
            LIMIT 1");
        $q->execute([':user' => $userId, ':paypal' => $paypalOrderId]);
        $order = $q->fetch(PDO::FETCH_ASSOC);
        if (!$order) return false;
        if ($this->isAlreadyPaid((int)$order['id'])) return true;

        $current = $this->apiRequest('GET', '/v2/checkout/orders/' . rawurlencode($paypalOrderId));
        if (($current['status'] ?? '') === 'COMPLETED') {
            return $this->verifyAndFulfilOrder($paypalOrderId);
        }
        if (($current['status'] ?? '') !== 'APPROVED') return false;
        $this->apiRequest('POST', '/v2/checkout/orders/' . rawurlencode($paypalOrderId) . '/capture', new \stdClass(), 'capture-' . $paypalOrderId);
        return $this->verifyAndFulfilOrder($paypalOrderId);
        return $this->verifyAndFulfilOrder($paypalOrderId);
    }

    /** Verify a PayPal webhook through PayPal's signature-verification endpoint. */
    public function verifyWebhook(array $headers, array $event): bool
    {
        $webhookId = trim((string)getenv('TOMFMC_PAYPAL_WEBHOOK_ID'));
        if ($webhookId === '') throw new RuntimeException('PayPal webhook ID is not configured.');
        $required = ['paypal-transmission-id','paypal-transmission-time','paypal-cert-url','paypal-auth-algo','paypal-transmission-sig'];
        $normalised = [];
        foreach ($headers as $name => $value) $normalised[strtolower((string)$name)] = (string)$value;
        foreach ($required as $name) if (($normalised[$name] ?? '') === '') return false;

        $payload = [
            'auth_algo' => $normalised['paypal-auth-algo'],
            'cert_url' => $normalised['paypal-cert-url'],
            'transmission_id' => $normalised['paypal-transmission-id'],
            'transmission_sig' => $normalised['paypal-transmission-sig'],
            'transmission_time' => $normalised['paypal-transmission-time'],
            'webhook_id' => $webhookId,
            'webhook_event' => $event,
        ];
        $result = $this->apiRequest('POST', '/v1/notifications/verify-webhook-signature', $payload);
        return ($result['verification_status'] ?? '') === 'SUCCESS';
    }

    /** Fulfil only after a server-side GET confirms a completed GBP capture. */
    public function verifyAndFulfilOrder(string $paypalOrderId): bool
    {
        if ($paypalOrderId === '' || strlen($paypalOrderId) > 80) return false;
        $q = $this->pdo->prepare('SELECT * FROM tomfmc_paypal_orders WHERE paypal_order_id=:id LIMIT 1');
        $q->execute([':id' => $paypalOrderId]);
        $order = $q->fetch(PDO::FETCH_ASSOC);
        if (!$order) return false;
        if ($order['status'] === 'paid') return true;

        $remote = $this->apiRequest('GET', '/v2/checkout/orders/' . rawurlencode($paypalOrderId));
        $purchaseUnits = $remote['purchase_units'] ?? [];
        if (!is_array($purchaseUnits) || count($purchaseUnits) !== 1) return false;
        $purchase = $purchaseUnits[0];
        $captures = $purchase['payments']['captures'] ?? [];
        if (!is_array($captures) || count($captures) !== 1) return false;
        $capture = $captures[0];
        $expectedMerchant = trim((string)getenv('TOMFMC_PAYPAL_MERCHANT_ID'));
        $expectedPence = (int)$order['amount_pence'];
        $actualPence = $this->safePence($capture['amount']['value'] ?? null);
        if (($remote['status'] ?? '') !== 'COMPLETED'
            || ($purchase['custom_id'] ?? '') !== $order['checkout_reference']
            || ($purchase['amount']['currency_code'] ?? '') !== 'GBP'
            || $this->safePence($purchase['amount']['value'] ?? null) !== $expectedPence
            || ($capture['status'] ?? '') !== 'COMPLETED'
            || ($capture['amount']['currency_code'] ?? '') !== 'GBP'
            || $actualPence !== $expectedPence
            || $expectedMerchant === ''
            || ($purchase['payee']['merchant_id'] ?? '') !== $expectedMerchant) {
            return false;
        }

        $key = $this->encryptionKey();
        $pin = TopUpVoucherService::generatePin();
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $ciphertext = base64_encode($nonce . sodium_crypto_secretbox($pin, $nonce, $key));
        $this->pdo->beginTransaction();
        try {
            $lock = $this->pdo->prepare('SELECT * FROM tomfmc_paypal_orders WHERE id=:id FOR UPDATE');
            $lock->execute([':id' => $order['id']]);
            $locked = $lock->fetch(PDO::FETCH_ASSOC);
            if (!$locked) throw new RuntimeException('PayPal payment order disappeared.');
            if ($locked['status'] === 'paid') {
                $this->pdo->commit();
                return true;
            }
            if ($locked['status'] !== 'pending' || $locked['paypal_order_id'] !== $paypalOrderId) {
                $this->pdo->commit();
                return false;
            }
            $account = $this->pdo->prepare("SELECT id FROM tomfmc_accounts WHERE id=:id AND account_type='payg' AND status='active' FOR UPDATE");
            $account->execute([':id' => $locked['account_id']]);
            if (!$account->fetchColumn()) throw new DomainException('The PAYG account is no longer active.');

            $voucher = $this->pdo->prepare("INSERT INTO tomfmc_topup_vouchers
                (account_id,amount_pence,pin_hash,status,created_by,expires_at,created_at)
                VALUES (:account,:amount,:hash,'issued',:actor,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 90 DAY),UTC_TIMESTAMP())");
            $voucher->execute([
                ':account' => $locked['account_id'], ':amount' => $expectedPence,
                ':hash' => password_hash($pin, PASSWORD_DEFAULT),
                ':actor' => 'paypal:' . $locked['checkout_reference'],
            ]);
            $voucherId = (int)$this->pdo->lastInsertId();
            $finish = $this->pdo->prepare("UPDATE tomfmc_paypal_orders
                SET status='paid',voucher_id=:voucher,pin_ciphertext=:pin,paid_at=UTC_TIMESTAMP()
                WHERE id=:id AND status='pending'");
            $finish->execute([':voucher' => $voucherId, ':pin' => $ciphertext, ':id' => $locked['id']]);
            if ($finish->rowCount() !== 1) throw new RuntimeException('PayPal payment was already processed.');
            $audit = $this->pdo->prepare("INSERT INTO tomfmc_audit
                (administrator_id,action,entity_type,entity_id,details,created_at)
                VALUES ('paypal-webhook','paypal_topup_paid','paypal_order',:id,:details,UTC_TIMESTAMP())");
            $audit->execute([':id' => (string)$locked['id'], ':details' => 'Voucher '.$voucherId.'; amount_pence='.$expectedPence]);
            $this->pdo->commit();
            return true;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    public function customerPin(int $userId, int $orderId): ?array
    {
        $q = $this->pdo->prepare("SELECT o.id,o.amount_pence,o.checkout_reference,o.pin_ciphertext,o.paid_at
            FROM tomfmc_paypal_orders o JOIN tomfmc_portal_users u ON u.account_id=o.account_id
            WHERE u.id=:user AND o.id=:order AND u.status='active' AND o.status='paid' LIMIT 1");
        $q->execute([':user' => $userId, ':order' => $orderId]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row || empty($row['pin_ciphertext'])) return null;
        $packed = base64_decode((string)$row['pin_ciphertext'], true);
        if ($packed === false || strlen($packed) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) return null;
        $nonce = substr($packed, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain = sodium_crypto_secretbox_open(substr($packed, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, $this->encryptionKey());
        if ($plain === false) throw new RuntimeException('Voucher PIN cannot be decrypted. Check the configured encryption key.');
        $row['pin'] = $plain;
        unset($row['pin_ciphertext']);
        return $row;
    }

    private function safePence(mixed $value): int
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) return -1;
        try { return Money::poundsToPence((string)$value); }
        catch (\InvalidArgumentException) { return -1; }
    }

    private function isAlreadyPaid(int $id): bool
    {
        $q = $this->pdo->prepare("SELECT status FROM tomfmc_paypal_orders WHERE id=:id");
        $q->execute([':id' => $id]);
        return $q->fetchColumn() === 'paid';
    }

    private function credentials(): array
    {
        $client = trim((string)getenv('TOMFMC_PAYPAL_CLIENT_ID'));
        $secret = trim((string)getenv('TOMFMC_PAYPAL_CLIENT_SECRET'));
        $merchant = trim((string)getenv('TOMFMC_PAYPAL_MERCHANT_ID'));
        if ($client === '' || $secret === '' || $merchant === '') {
            throw new RuntimeException('PayPal is not configured. Please contact the billing team.');
        }
        return [$client, $secret, $this->apiBase()];
    }

    private function apiBase(): string
    {
        return strtolower(trim((string)getenv('TOMFMC_PAYPAL_ENV'))) === 'live'
            ? 'https://api-m.paypal.com' : 'https://api-m.sandbox.paypal.com';
    }

    private function accessToken(): string
    {
        [$client, $secret, $base] = $this->credentials();
        if (!function_exists('curl_init')) throw new RuntimeException('PHP cURL is required for PayPal payments.');
        $ch = curl_init($base . '/v1/oauth2/token');
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => 'grant_type=client_credentials',
            CURLOPT_HTTPHEADER => ['Accept: application/json','Accept-Language: en_GB'],
            CURLOPT_USERPWD => $client . ':' . $secret, CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 20,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $data = is_string($body) ? json_decode($body, true) : null;
        if ($status < 200 || $status >= 300 || !is_array($data) || empty($data['access_token'])) {
            throw new RuntimeException('PayPal authentication failed. Check the API credentials and environment.');
        }
        return (string)$data['access_token'];
    }

    private function apiRequest(string $method, string $path, array|object|null $payload = null, ?string $requestId = null): array
    {
        if (!function_exists('curl_init')) throw new RuntimeException('PHP cURL is required for PayPal payments.');
        $token = $this->accessToken();
        $ch = curl_init($this->apiBase() . $path);
        $headers = ['Authorization: Bearer ' . $token, 'Accept: application/json', 'Content-Type: application/json'];
        if ($requestId !== null) $headers[] = 'PayPal-Request-Id: ' . substr($requestId, 0, 108);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 20,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        if ($payload !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_THROW_ON_ERROR));
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if (!is_string($body) || $status < 200 || $status >= 300) {
            throw new RuntimeException('PayPal API request failed (HTTP ' . $status . '). ' . ($error !== '' ? 'Transport error.' : 'Check the PayPal merchant configuration.'));
        }
        if ($body === '') return [];
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) throw new RuntimeException('PayPal returned an invalid response.');
        return $decoded;
    }

    private function encryptionKey(): string
    {
        $key = base64_decode(trim((string)getenv('TOMFMC_VOUCHER_ENCRYPTION_KEY')), true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new RuntimeException('Set TOMFMC_VOUCHER_ENCRYPTION_KEY to a base64-encoded 32-byte secret.');
        }
        return $key;
    }
}
