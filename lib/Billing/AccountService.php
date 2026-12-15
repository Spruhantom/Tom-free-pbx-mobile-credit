<?php
declare(strict_types=1);

namespace TomFMC\Billing;

use DomainException;
use PDO;
use Throwable;

final class AccountService
{
    public function __construct(private readonly PDO $pdo) {}

    public function adjustBalance(int $accountId, int $deltaPence, string $reason, string $administratorId): int
    {
        if ($accountId < 1 || $deltaPence === 0 || trim($reason) === '' || trim($administratorId) === '') {
            throw new DomainException('Account, non-zero adjustment, reason and administrator are required.');
        }

        $this->pdo->beginTransaction();
        try {
            $query = $this->pdo->prepare('SELECT balance_pence, credit_limit_pence, status, account_type FROM tomfmc_accounts WHERE id = :id FOR UPDATE');
            $query->execute([':id' => $accountId]);
            $account = $query->fetch(PDO::FETCH_ASSOC);
            if (!$account || $account['status'] !== 'active' || $account['account_type'] !== 'payg') {
                throw new DomainException('Active account not found.');
            }

            $newBalance = (int)$account['balance_pence'] + $deltaPence;
            if ($newBalance < -((int)$account['credit_limit_pence'])) {
                throw new DomainException('Adjustment would exceed the account credit limit.');
            }

            $update = $this->pdo->prepare('UPDATE tomfmc_accounts SET balance_pence = :balance, updated_at = UTC_TIMESTAMP() WHERE id = :id');
            $update->execute([':balance' => $newBalance, ':id' => $accountId]);

            $ledger = $this->pdo->prepare(
                "INSERT INTO tomfmc_ledger
                    (account_id, entry_type, amount_pence, balance_after_pence, reference_type,
                     reference_id, idempotency_key, description, created_at)
                 VALUES (:account, 'adjustment', :amount, :balance, 'admin_adjustment',
                         :reference, :key, :description, UTC_TIMESTAMP())"
            );
            $key = 'admin-adjustment:' . bin2hex(random_bytes(16));
            $ledger->execute([
                ':account' => $accountId, ':amount' => $deltaPence, ':balance' => $newBalance,
                ':reference' => $key, ':key' => $key, ':description' => mb_substr($reason, 0, 255),
            ]);

            $audit = $this->pdo->prepare(
                'INSERT INTO tomfmc_audit (administrator_id, action, entity_type, entity_id, details, created_at)
                 VALUES (:actor, :action, :type, :id, :details, UTC_TIMESTAMP())'
            );
            $audit->execute([
                ':actor' => $administratorId, ':action' => 'balance_adjusted', ':type' => 'account',
                ':id' => (string)$accountId, ':details' => $deltaPence . ' pence; ' . $reason,
            ]);

            $this->pdo->commit();
            return $newBalance;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }
}
