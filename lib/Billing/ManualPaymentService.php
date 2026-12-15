<?php
declare(strict_types=1);

namespace TomFMC\Billing;

use DomainException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Transactional manual payment workflow.
 *
 * The caller must pass the FreePBX database connection through a PDO adapter
 * and enforce administrator authentication, permission checks and CSRF before
 * calling approve(). No payment details such as PAN or CVV are accepted.
 */
final class ManualPaymentService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function recordPending(int $accountId, int $amountPence, ?string $reference, ?string $notes, string $administratorId): int
    {
        if ($accountId < 1 || $amountPence < 1 || trim($administratorId) === '') {
            throw new DomainException('A valid account and positive payment amount are required.');
        }

        $this->pdo->beginTransaction();
        try {
            $account = $this->pdo->prepare("SELECT id FROM tomfmc_accounts WHERE id = :id AND account_type = 'payg' AND status = 'active' FOR UPDATE");
            $account->execute([':id' => $accountId]);
            if (!$account->fetch(PDO::FETCH_ASSOC)) {
                throw new DomainException('Manual PAYG top-ups require an active PAYG account.');
            }

            $statement = $this->pdo->prepare(
            "INSERT INTO tomfmc_payments
                (account_id, amount_pence, payment_method, status, external_reference, notes, created_at)
             VALUES
                (:account_id, :amount_pence, 'manual', 'pending', :external_reference, :notes, UTC_TIMESTAMP())"
        );
        $statement->execute([
            ':account_id' => $accountId,
            ':amount_pence' => $amountPence,
            ':external_reference' => $reference,
            ':notes' => $notes,
        ]);

            $paymentId = (int)$this->pdo->lastInsertId();
            $audit = $this->pdo->prepare(
                "INSERT INTO tomfmc_audit (administrator_id, action, entity_type, entity_id, details, created_at)
                 VALUES (:actor, 'manual_payment_submitted', 'payment', :id, :details, UTC_TIMESTAMP())"
            );
            $audit->execute([':actor' => $administratorId, ':id' => (string)$paymentId, ':details' => 'Pending manual top-up for account ' . $accountId]);
            $this->pdo->commit();
            return $paymentId;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    public function approve(int $paymentId, string $administratorId): void
    {
        if ($paymentId < 1 || trim($administratorId) === '') {
            throw new DomainException('A payment and authenticated administrator are required.');
        }

        $this->pdo->beginTransaction();
        try {
            $paymentQuery = $this->pdo->prepare(
                'SELECT id, account_id, amount_pence, status
                   FROM tomfmc_payments
                  WHERE id = :id
                  FOR UPDATE'
            );
            $paymentQuery->execute([':id' => $paymentId]);
            $payment = $paymentQuery->fetch(PDO::FETCH_ASSOC);

            if (!$payment || $payment['status'] !== ManualPaymentPolicy::PENDING) {
                throw new DomainException('Payment does not exist or is no longer pending.');
            }

            $accountQuery = $this->pdo->prepare(
                "SELECT id, balance_pence, status, account_type
                   FROM tomfmc_accounts
                  WHERE id = :id
                  FOR UPDATE"
            );
            $accountQuery->execute([':id' => (int) $payment['account_id']]);
            $account = $accountQuery->fetch(PDO::FETCH_ASSOC);

            if (!$account || $account['status'] !== 'active' || $account['account_type'] !== 'payg') {
                throw new DomainException('Manual top-ups can only be approved for active PAYG accounts.');
            }

            $amount = (int) $payment['amount_pence'];
            $newBalance = (int) $account['balance_pence'] + $amount;

            $updateAccount = $this->pdo->prepare(
                'UPDATE tomfmc_accounts SET balance_pence = :balance, updated_at = UTC_TIMESTAMP() WHERE id = :id'
            );
            $updateAccount->execute([':balance' => $newBalance, ':id' => (int) $account['id']]);

            $approvePayment = $this->pdo->prepare(
                "UPDATE tomfmc_payments
                    SET status = 'approved', administrator_id = :administrator_id, approved_at = UTC_TIMESTAMP()
                  WHERE id = :id AND status = 'pending'"
            );
            $approvePayment->execute([
                ':administrator_id' => $administratorId,
                ':id' => $paymentId,
            ]);
            if ($approvePayment->rowCount() !== 1) {
                throw new RuntimeException('Payment approval lost its pending-state race.');
            }

            $ledger = $this->pdo->prepare(
                "INSERT INTO tomfmc_ledger
                    (account_id, entry_type, amount_pence, balance_after_pence, reference_type,
                     reference_id, idempotency_key, description, created_at)
                 VALUES
                    (:account_id, 'credit', :amount, :balance, 'manual_payment',
                     :reference_id, :idempotency_key, 'Administrator-approved manual payment', UTC_TIMESTAMP())"
            );
            $ledger->execute([
                ':account_id' => (int) $account['id'],
                ':amount' => $amount,
                ':balance' => $newBalance,
                ':reference_id' => (string) $paymentId,
                ':idempotency_key' => 'manual-payment:' . $paymentId,
            ]);

            $audit = $this->pdo->prepare(
                "INSERT INTO tomfmc_audit
                    (administrator_id, action, entity_type, entity_id, details, created_at)
                 VALUES
                    (:administrator_id, 'manual_payment_approved', 'payment', :entity_id, :details, UTC_TIMESTAMP())"
            );
            $audit->execute([
                ':administrator_id' => $administratorId,
                ':entity_id' => (string) $paymentId,
                ':details' => 'Credited ' . $amount . ' pence to account ' . (int) $account['id'],
            ]);

            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function reject(int $paymentId, string $administratorId, string $reason): void
    {
        if ($paymentId < 1 || trim($administratorId) === '' || trim($reason) === '') {
            throw new DomainException('A payment, administrator and rejection reason are required.');
        }

        $this->pdo->beginTransaction();
        try {
            $query = $this->pdo->prepare(
                "UPDATE tomfmc_payments
                    SET status = 'rejected', administrator_id = :administrator_id, notes = CONCAT(COALESCE(notes, ''), :reason_suffix)
                  WHERE id = :id AND status = 'pending'"
            );
            $query->execute([
                ':administrator_id' => $administratorId,
                ':reason_suffix' => "\nRejection reason: " . $reason,
                ':id' => $paymentId,
            ]);

            if ($query->rowCount() !== 1) {
                throw new DomainException('Payment does not exist or is no longer pending.');
            }

            $audit = $this->pdo->prepare(
                "INSERT INTO tomfmc_audit
                    (administrator_id, action, entity_type, entity_id, details, created_at)
                 VALUES
                    (:administrator_id, 'manual_payment_rejected', 'payment', :entity_id, :details, UTC_TIMESTAMP())"
            );
            $audit->execute([
                ':administrator_id' => $administratorId,
                ':entity_id' => (string) $paymentId,
                ':details' => $reason,
            ]);

            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }
}
