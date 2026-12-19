<?php
declare(strict_types=1);

namespace TomFMC\Billing;

use DomainException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Single-use, administrator-issued telephone top-up vouchers.
 * PINs are never stored or logged in plaintext.
 */
final class TopUpVoucherService
{
    private const ACCOUNT_ATTEMPT_LIMIT = 5;
    private const CALLER_ATTEMPT_LIMIT = 10;
    private const ATTEMPT_WINDOW_MINUTES = 15;

    public function __construct(private readonly PDO $pdo) {}

    public static function generatePin(): string
    {
        $digits = '';
        for ($i = 0; $i < 12; $i++) {
            $digits .= (string) random_int(0, 9);
        }
        return $digits;
    }

    /** Stable, non-reversible caller identifier for rate limiting and audit. */
    public static function callerHash(string $callerId, string $secret): string
    {
        if (strlen($secret) < 32) {
            throw new RuntimeException('TOMFMC_IVR_HASH_KEY must contain at least 32 characters.');
        }
        $normalised = preg_replace('/[^0-9+]/', '', $callerId) ?? '';
        if ($normalised === '') {
            $normalised = 'anonymous';
        }
        return hash_hmac('sha256', substr($normalised, 0, 64), $secret);
    }

    public static function isValidPin(string $pin): bool
    {
        return preg_match('/^\d{12}$/D', $pin) === 1;
    }

    /** Issue a voucher after an administrator has independently confirmed payment. */
    public function issue(int $accountId, int $amountPence, string $actor, ?string $expiresAt = null): string
    {
        if ($accountId < 1 || $amountPence < 100 || $amountPence > 50000 || trim($actor) === '') {
            throw new DomainException('Voucher requires an account and a value between £1.00 and £500.00.');
        }
        if ($expiresAt !== null && !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $expiresAt)) {
            throw new DomainException('Voucher expiry must use UTC YYYY-MM-DD HH:MM:SS.');
        }

        if ($expiresAt === null) $expiresAt = gmdate('Y-m-d H:i:s', time() + 90 * 86400);

        $pin = self::generatePin();
        $q = $this->pdo->prepare("SELECT id FROM tomfmc_accounts WHERE id=:id AND account_type='payg' AND status='active' FOR UPDATE");
        $this->pdo->beginTransaction();
        try {
            $q->execute([':id' => $accountId]);
            if (!$q->fetchColumn()) {
                throw new DomainException('An active PAYG account was not found.');
            }
            $insert = $this->pdo->prepare("INSERT INTO tomfmc_topup_vouchers
                (account_id, amount_pence, pin_hash, status, created_by, expires_at, created_at)
                VALUES (:account, :amount, :hash, 'issued', :actor, :expires, UTC_TIMESTAMP())");
            $insert->execute([
                ':account' => $accountId,
                ':amount' => $amountPence,
                ':hash' => password_hash($pin, PASSWORD_DEFAULT),
                ':actor' => substr($actor, 0, 190),
                ':expires' => $expiresAt,
            ]);
            $id = (int)$this->pdo->lastInsertId();
            $audit = $this->pdo->prepare("INSERT INTO tomfmc_audit
                (administrator_id, action, entity_type, entity_id, details, created_at)
                VALUES (:actor, 'topup_voucher_issued', 'topup_voucher', :id, :details, UTC_TIMESTAMP())");
            $audit->execute([':actor' => substr($actor, 0, 190), ':id' => (string)$id, ':details' => 'Account '.$accountId.'; amount_pence='.$amountPence]);
            $this->pdo->commit();
            return $pin;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Redeem from the IVR. Returns the credited amount in pence.
     *
     * The account row serialises redemptions for one account. A MySQL advisory
     * lock serialises attempts from the same caller across different accounts,
     * so concurrent requests cannot race past the caller-wide rate limit.
     * The voucher consume, balance update and ledger insert are one transaction.
     */
    public function redeem(int $accountId, string $pin, string $callerId): int
    {
        // Malformed PINs and unknown account numbers are still counted as
        // attempts. Do not let invalid input bypass caller throttling.
        $accountId = max(0, $accountId);

        $hashKey = getenv('TOMFMC_IVR_HASH_KEY');
        if (!is_string($hashKey) || strlen($hashKey) < 32) {
            throw new RuntimeException('Telephone top-up is unavailable: configure TOMFMC_IVR_HASH_KEY.');
        }
        $callerHash = self::callerHash($callerId, $hashKey);
        $lockName = 'tomfmc_ivr_' . substr($callerHash, 0, 48);
        $lockQ = $this->pdo->prepare('SELECT GET_LOCK(:lock_name, 5)');
        $lockQ->execute([':lock_name' => $lockName]);
        if ((int)$lockQ->fetchColumn() !== 1) {
            throw new DomainException('Too many attempts. Please try again later.');
        }

        try {
            $this->pdo->beginTransaction();
            try {
                $accountQ = $this->pdo->prepare("SELECT id,balance_pence,status,account_type FROM tomfmc_accounts WHERE id=:id FOR UPDATE");
                $accountQ->execute([':id' => $accountId]);
                $account = $accountQ->fetch(PDO::FETCH_ASSOC);

                $attempts = $this->pdo->prepare("SELECT COUNT(*) FROM tomfmc_topup_attempts
                    WHERE account_id=:account AND created_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL " . self::ATTEMPT_WINDOW_MINUTES . " MINUTE)");
                $attempts->execute([':account' => $accountId]);
                if ((int)$attempts->fetchColumn() >= self::ACCOUNT_ATTEMPT_LIMIT) {
                    throw new DomainException('Too many attempts. Please try again later.');
                }

                $callerAttempts = $this->pdo->prepare("SELECT COUNT(*) FROM tomfmc_topup_attempts
                    WHERE caller_hash=:caller AND created_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL " . self::ATTEMPT_WINDOW_MINUTES . " MINUTE)");
                $callerAttempts->execute([':caller' => $callerHash]);
                if ((int)$callerAttempts->fetchColumn() >= self::CALLER_ATTEMPT_LIMIT) {
                    throw new DomainException('Too many attempts. Please try again later.');
                }

                $attempt = $this->pdo->prepare("INSERT INTO tomfmc_topup_attempts (account_id, caller_hash, successful, created_at)
                    VALUES (:account, :caller, 0, UTC_TIMESTAMP())");
                $attempt->execute([':account' => $accountId, ':caller' => $callerHash]);
                $attemptId = (int)$this->pdo->lastInsertId();

                if (!$account || $account['status'] !== 'active' || $account['account_type'] !== 'payg'
                    || !self::isValidPin($pin)) {
                    // Keep the failed attempt even though the account or PIN is invalid.
                    $this->pdo->commit();
                    throw new DomainException('Voucher could not be redeemed.');
                }

                $voucherQ = $this->pdo->prepare("SELECT id,amount_pence,pin_hash FROM tomfmc_topup_vouchers
                    WHERE account_id=:account AND status='issued'
                      AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP())
                    ORDER BY id DESC FOR UPDATE");
                $voucherQ->execute([':account' => $accountId]);
                $matched = null;
                foreach ($voucherQ->fetchAll(PDO::FETCH_ASSOC) as $voucher) {
                    if (password_verify($pin, (string)$voucher['pin_hash'])) {
                        $matched = $voucher;
                        break;
                    }
                }
                if (!$matched) {
                    // Commit the failed attempt so throttling survives an invalid PIN.
                    $this->pdo->commit();
                    throw new DomainException('Voucher could not be redeemed.');
                }

                $newBalance = (int)$account['balance_pence'] + (int)$matched['amount_pence'];
                if ($newBalance > 2000000000) throw new DomainException('Account balance limit reached.');
                $consume = $this->pdo->prepare("UPDATE tomfmc_topup_vouchers
                    SET status='redeemed', redeemed_at=UTC_TIMESTAMP(), redeemed_caller_hash=:caller
                    WHERE id=:id AND status='issued'
                      AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP())");
                $consume->execute([':caller' => $callerHash, ':id' => $matched['id']]);
                if ($consume->rowCount() !== 1) throw new DomainException('Voucher could not be redeemed.');

                $update = $this->pdo->prepare("UPDATE tomfmc_accounts SET balance_pence=:balance, updated_at=UTC_TIMESTAMP() WHERE id=:id");
                $update->execute([':balance' => $newBalance, ':id' => $accountId]);
                $ledger = $this->pdo->prepare("INSERT INTO tomfmc_ledger
                    (account_id,entry_type,amount_pence,balance_after_pence,reference_type,reference_id,idempotency_key,description,created_at)
                    VALUES (:account,'topup_voucher',:amount,:balance,'voucher',:ref,:key,'Telephone top-up voucher',UTC_TIMESTAMP())");
                $ledger->execute([
                    ':account' => $accountId, ':amount' => (int)$matched['amount_pence'],
                    ':balance' => $newBalance, ':ref' => (string)$matched['id'],
                    ':key' => 'topup_voucher:'.$matched['id'],
                ]);
                $mark = $this->pdo->prepare("UPDATE tomfmc_topup_attempts SET successful=1 WHERE id=:id");
                $mark->execute([':id' => $attemptId]);

                $audit = $this->pdo->prepare("INSERT INTO tomfmc_audit
                    (administrator_id, action, entity_type, entity_id, details, created_at)
                    VALUES ('telephone-ivr', 'topup_voucher_redeemed', 'account', :id, :details, UTC_TIMESTAMP())");
                $audit->execute([':id' => (string)$accountId, ':details' => 'voucher_id='.$matched['id'].'; amount_pence='.$matched['amount_pence']]);

                $this->pdo->commit();
                return (int)$matched['amount_pence'];
            } catch (Throwable $e) {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                throw $e;
            }
        } finally {
            // The AGI process exits immediately after this call; if release
            // fails, connection close releases the advisory lock. Never turn
            // a committed voucher credit into a reported redemption failure.
            try {
                $release = $this->pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
                $release->execute([':lock_name' => $lockName]);
            } catch (Throwable) {
                // Deliberately do not log caller identifiers or request data.
            }
        }
    }
}
