<?php
declare(strict_types=1);

namespace TomFMC\Billing;

use DomainException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * SumUp Hosted Checkout integration for customer PAYG top-ups.
 * Payment notifications are only hints: the checkout is retrieved from SumUp
 * and its merchant, reference, amount, currency and PAID state are verified.
 */
final class SumUpCheckoutService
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
        $apiKey = trim((string)getenv('TOMFMC_SUMUP_API_KEY'));
        $merchant = trim((string)getenv('TOMFMC_SUMUP_MERCHANT_CODE'));
        if ($apiKey === '' || $merchant === '') {
            throw new RuntimeException('Online payments are not configured. Please contact the billing team.');
        }
        if (!preg_match('~^https://[a-z0-9.-]+(?::[0-9]+)?(?:/[^?#]*)?$~i', $portalBaseUrl)) {
            throw new RuntimeException('The secure customer portal URL is not configured.');
        }

        $accountQ = $this->pdo->prepare("SELECT a.id FROM tomfmc_portal_users u
            JOIN tomfmc_accounts a ON a.id=u.account_id
            WHERE u.id=:user AND u.status='active' AND a.status='active' AND a.account_type='payg'");
        $accountQ->execute([':user' => $userId]);
        $accountId = (int)$accountQ->fetchColumn();
        if ($accountId < 1) throw new DomainException('Online top-ups are only available for active PAYG accounts.');

        $reference = 'TOMFMC-' . bin2hex(random_bytes(16));
        $insert = $this->pdo->prepare("INSERT INTO tomfmc_sumup_orders
            (account_id, checkout_reference, amount_pence, currency, status, created_at)
            VALUES (:account,:reference,:amount,'GBP','creating',UTC_TIMESTAMP())");
        $insert->execute([':account' => $accountId, ':reference' => $reference, ':amount' => $amountPence]);
        $orderId = (int)$this->pdo->lastInsertId();

        $payload = [
            'checkout_reference' => $reference,
            'amount' => $amountPence / 100,
            'currency' => 'GBP',
            'merchant_code' => $merchant,
            'description' => 'Tom FreePBX telephone credit',
            'hosted_checkout' => ['enabled' => true],
            'return_url' => rtrim($portalBaseUrl, '/') . '/sumup-webhook.php',
            'redirect_url' => rtrim($portalBaseUrl, '/') . '/portal.php?payment_return=1',
            'valid_until' => gmdate('Y-m-d\TH:i:s\Z', time() + 1800),
        ];
        try {
            $response = $this->request('POST', '/v0.1/checkouts', $apiKey, $payload);
            $checkoutId = (string)($response['id'] ?? '');
            $checkoutUrl = (string)($response['hosted_checkout_url'] ?? '');
            if ($checkoutId === '' || !preg_match('~^https://checkout\.sumup\.com/~i', $checkoutUrl)) {
                throw new RuntimeException('SumUp did not return a valid Hosted Checkout URL.');
            }
            $update = $this->pdo->prepare("UPDATE tomfmc_sumup_orders SET checkout_id=:checkout, checkout_url=:url, status='pending'
                WHERE id=:id AND status='creating'");
            $update->execute([':checkout' => $checkoutId, ':url' => $checkoutUrl, ':id' => $orderId]);
            if ($update->rowCount() !== 1) throw new RuntimeException('Unable to save the payment checkout.');
            return $checkoutUrl;
        } catch (Throwable $e) {
            $fail = $this->pdo->prepare("UPDATE tomfmc_sumup_orders SET status='failed' WHERE id=:id AND status='creating'");
            $fail->execute([':id' => $orderId]);
            throw $e;
        }
    }

    /**
     * Create a non-hosted checkout for the SumUp Swift Checkout wallet UI.
     * The browser receives only the checkout ID; the API key stays server-side.
     */
    public function createWalletCheckoutForCustomer(int $userId, int $amountPence, string $portalBaseUrl): array
    {
        self::validateAmountPence($amountPence);
        $apiKey = trim((string)getenv('TOMFMC_SUMUP_API_KEY'));
        $merchant = trim((string)getenv('TOMFMC_SUMUP_MERCHANT_CODE'));
        if ($apiKey === '' || $merchant === '') {
            throw new RuntimeException('SumUp online payments are not configured.');
        }
        if (!preg_match('~^https://[a-z0-9.-]+(?::[0-9]+)?(?:/[^?#]*)?$~i', $portalBaseUrl)) {
            throw new RuntimeException('The secure customer portal URL is not configured.');
        }

        $accountQ = $this->pdo->prepare("SELECT a.id FROM tomfmc_portal_users u
            JOIN tomfmc_accounts a ON a.id=u.account_id
            WHERE u.id=:user AND u.status='active' AND a.status='active' AND a.account_type='payg'");
        $accountQ->execute([':user' => $userId]);
        $accountId = (int)$accountQ->fetchColumn();
        if ($accountId < 1) throw new DomainException('Wallet top-ups are only available for active PAYG accounts.');

        $reference = 'TOMFMC-WALLET-' . bin2hex(random_bytes(16));
        $insert = $this->pdo->prepare("INSERT INTO tomfmc_sumup_orders
            (account_id, checkout_reference, amount_pence, currency, status, created_at)
            VALUES (:account,:reference,:amount,'GBP','creating',UTC_TIMESTAMP())");
        $insert->execute([':account' => $accountId, ':reference' => $reference, ':amount' => $amountPence]);
        $orderId = (int)$this->pdo->lastInsertId();

        try {
            $payload = [
                'checkout_reference' => $reference,
                'amount' => $amountPence / 100,
                'currency' => 'GBP',
                'merchant_code' => $merchant,
                'description' => 'Tom FreePBX telephone credit',
                'return_url' => rtrim($portalBaseUrl, '/') . '/sumup-webhook.php',
                'redirect_url' => rtrim($portalBaseUrl, '/') . '/portal.php?sumup_wallet_return=1',
                'valid_until' => gmdate('Y-m-d\\TH:i:s\\Z', time() + 1800),
            ];
            $response = $this->request('POST', '/v0.1/checkouts', $apiKey, $payload);
            $checkoutId = (string)($response['id'] ?? '');
            if ($checkoutId === '') throw new RuntimeException('SumUp did not return a wallet checkout ID.');
            $update = $this->pdo->prepare("UPDATE tomfmc_sumup_orders SET checkout_id=:checkout,status='pending'
                WHERE id=:id AND status='creating'");
            $update->execute([':checkout' => $checkoutId, ':id' => $orderId]);
            if ($update->rowCount() !== 1) throw new RuntimeException('Unable to save the wallet checkout.');
            return ['order_id' => $orderId, 'checkout_id' => $checkoutId];
        } catch (Throwable $e) {
            $fail = $this->pdo->prepare("UPDATE tomfmc_sumup_orders SET status='failed' WHERE id=:id AND status='creating'");
            $fail->execute([':id' => $orderId]);
            throw $e;
        }
    }

    /** Wallet confirmation is account-scoped before the normal server-side verification. */
    public function verifyAndFulfilForCustomer(int $userId, string $checkoutId): bool
    {
        if ($checkoutId === '' || strlen($checkoutId) > 100) return false;
        $q = $this->pdo->prepare("SELECT o.id FROM tomfmc_sumup_orders o
            JOIN tomfmc_portal_users u ON u.account_id=o.account_id
            WHERE u.id=:user AND u.status='active' AND o.checkout_id=:checkout LIMIT 1");
        $q->execute([':user' => $userId, ':checkout' => $checkoutId]);
        if (!$q->fetchColumn()) return false;
        return $this->verifyAndFulfil($checkoutId);
    }

    /** Verify a webhook by retrieving the checkout directly from SumUp. */
    public function verifyAndFulfil(string $checkoutId): bool
    {
        if ($checkoutId === '' || strlen($checkoutId) > 100) return false;
        $apiKey = trim((string)getenv('TOMFMC_SUMUP_API_KEY'));
        $merchant = trim((string)getenv('TOMFMC_SUMUP_MERCHANT_CODE'));
        if ($apiKey === '' || $merchant === '') throw new RuntimeException('SumUp credentials are not configured.');

        $q = $this->pdo->prepare('SELECT * FROM tomfmc_sumup_orders WHERE checkout_id=:id LIMIT 1');
        $q->execute([':id' => $checkoutId]);
        $order = $q->fetch(PDO::FETCH_ASSOC);
        if (!$order) return false;
        if ($order['status'] === 'paid') return true;

        $checkout = $this->request('GET', '/v0.1/checkouts/' . rawurlencode($checkoutId), $apiKey);
        $expectedAmount = (int)$order['amount_pence'];
        $actualAmount = isset($checkout['amount']) ? Money::poundsToPence(number_format((float)$checkout['amount'], 2, '.', '')) : -1;
        if (($checkout['currency'] ?? '') !== 'GBP'
            || ($checkout['merchant_code'] ?? '') !== $merchant
            || ($checkout['checkout_reference'] ?? '') !== $order['checkout_reference']
            || $actualAmount !== $expectedAmount) {
            return false;
        }
        $checkoutStatus = (string)($checkout['status'] ?? '');
        if ($checkoutStatus !== 'PAID') {
            if (in_array($checkoutStatus, ['FAILED', 'EXPIRED'], true)) {
                $statusUpdate = $this->pdo->prepare("UPDATE tomfmc_sumup_orders SET status=:status WHERE id=:id AND status='pending'");
                $statusUpdate->execute([':status' => strtolower($checkoutStatus), ':id' => $order['id']]);
            }
            return false;
        }

        $key = $this->encryptionKey();
        $pin = TopUpVoucherService::generatePin();
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $ciphertext = base64_encode($nonce . sodium_crypto_secretbox($pin, $nonce, $key));

        $this->pdo->beginTransaction();
        try {
            $lock = $this->pdo->prepare('SELECT * FROM tomfmc_sumup_orders WHERE id=:id FOR UPDATE');
            $lock->execute([':id' => $order['id']]);
            $locked = $lock->fetch(PDO::FETCH_ASSOC);
            if (!$locked) throw new RuntimeException('Payment order disappeared.');
            if ($locked['status'] === 'paid') {
                $this->pdo->commit();
                return true;
            }
            if ($locked['status'] !== 'pending' || $locked['checkout_id'] !== $checkoutId) {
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
                ':account' => $locked['account_id'],
                ':amount' => $expectedAmount,
                ':hash' => password_hash($pin, PASSWORD_DEFAULT),
                ':actor' => 'sumup:' . $locked['checkout_reference'],
            ]);
            $voucherId = (int)$this->pdo->lastInsertId();

            $finish = $this->pdo->prepare("UPDATE tomfmc_sumup_orders
                SET status='paid',voucher_id=:voucher,pin_ciphertext=:pin,paid_at=UTC_TIMESTAMP()
                WHERE id=:id AND status='pending'");
            $finish->execute([':voucher' => $voucherId, ':pin' => $ciphertext, ':id' => $locked['id']]);
            if ($finish->rowCount() !== 1) throw new RuntimeException('Payment was already processed.');

            $audit = $this->pdo->prepare("INSERT INTO tomfmc_audit
                (administrator_id,action,entity_type,entity_id,details,created_at)
                VALUES ('sumup-webhook','sumup_topup_paid','sumup_order',:id,:details,UTC_TIMESTAMP())");
            $audit->execute([':id' => (string)$locked['id'], ':details' => 'Voucher '.$voucherId.'; amount_pence='.$expectedAmount]);
            $this->pdo->commit();
            return true;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    /** Authenticated customer retrieval; PIN remains encrypted at rest for later access. */
    public function customerPin(int $userId, int $orderId): ?array
    {
        $q = $this->pdo->prepare("SELECT o.id,o.amount_pence,o.checkout_reference,o.pin_ciphertext,o.paid_at
            FROM tomfmc_sumup_orders o
            JOIN tomfmc_portal_users u ON u.account_id=o.account_id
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

    private function encryptionKey(): string
    {
        $encoded = trim((string)getenv('TOMFMC_VOUCHER_ENCRYPTION_KEY'));
        $key = base64_decode($encoded, true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new RuntimeException('Set TOMFMC_VOUCHER_ENCRYPTION_KEY to a base64-encoded 32-byte secret.');
        }
        return $key;
    }

    private function request(string $method, string $path, string $apiKey, ?array $payload = null): array
    {
        if (!function_exists('curl_init')) throw new RuntimeException('PHP cURL is required for SumUp payments.');
        $ch = curl_init('https://api.sumup.com' . $path);
        $headers = ['Authorization: Bearer ' . $apiKey, 'Accept: application/json', 'Content-Type: application/json'];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        if ($payload !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_THROW_ON_ERROR));
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if (!is_string($body) || $status < 200 || $status >= 300) {
            throw new RuntimeException('SumUp API request failed (HTTP ' . $status . '). ' . ($error !== '' ? 'Transport error.' : 'Check merchant configuration and API credentials.'));
        }
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) throw new RuntimeException('SumUp returned an invalid response.');
        return $decoded;
    }
}
