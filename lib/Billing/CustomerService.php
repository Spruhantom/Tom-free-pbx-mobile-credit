<?php
declare(strict_types=1);

namespace TomFMC\Billing;

use DomainException;
use PDO;
use Throwable;

final class CustomerService
{
    public function __construct(private readonly PDO $pdo) {}

    public function create(array $customer, string $accountType, array $extensions, string $administratorId): int
    {
        $name = trim((string)($customer['display_name'] ?? ''));
        $email = trim((string)($customer['email'] ?? ''));
        $company = trim((string)($customer['company_name'] ?? ''));
        $address = trim((string)($customer['billing_address'] ?? ''));
        if ($name === '' || mb_strlen($name) > 190 || trim($administratorId) === '') {
            throw new DomainException('Customer name is required and must be 190 characters or fewer.');
        }
        if ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190)) {
            throw new DomainException('A valid email address is required.');
        }
        if (!in_array($accountType, ['payg', 'contract'], true)) {
            throw new DomainException('Account type must be payg or contract.');
        }

        $extensions = $this->normaliseExtensions($extensions);
        $this->pdo->beginTransaction();
        try {
            $insert = $this->pdo->prepare(
                "INSERT INTO tomfmc_customers
                    (display_name, email, company_name, billing_address, status, created_at, updated_at)
                 VALUES (:name, :email, :company, :address, 'active', UTC_TIMESTAMP(), UTC_TIMESTAMP())"
            );
            $insert->execute([':name' => $name, ':email' => $email !== '' ? $email : null, ':company' => $company !== '' ? $company : null, ':address' => $address !== '' ? $address : null]);
            $customerId = (int)$this->pdo->lastInsertId();

            $account = $this->pdo->prepare(
                "INSERT INTO tomfmc_accounts
                    (customer_id, account_type, currency, balance_pence, credit_limit_pence,
                     low_balance_pence, status, created_at, updated_at)
                 VALUES (:customer, :type, 'GBP', 0, 0, 500, 'active', UTC_TIMESTAMP(), UTC_TIMESTAMP())"
            );
            $account->execute([':customer' => $customerId, ':type' => $accountType]);
            $accountId = (int)$this->pdo->lastInsertId();

            $this->assignExtensions($accountId, $extensions);
            $this->audit($administratorId, 'customer_created', 'customer', $customerId, 'Created customer and billing account');

            $this->pdo->commit();
            return $accountId;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    public function assignExtension(int $accountId, string $extension, string $administratorId): void
    {
        $items = $this->normaliseExtensions([$extension]);
        $this->pdo->beginTransaction();
        try {
            $check = $this->pdo->prepare("SELECT id FROM tomfmc_accounts WHERE id = :id AND status = 'active' FOR UPDATE");
            $check->execute([':id' => $accountId]);
            if (!$check->fetch(PDO::FETCH_ASSOC)) {
                throw new DomainException('Active billing account not found.');
            }
            $this->assignExtensions($accountId, $items);
            $this->audit($administratorId, 'extension_assigned', 'account', $accountId, 'Assigned extension ' . $items[0]);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    public function unassignExtension(int $extensionId, string $administratorId): void
    {
        if ($extensionId < 1 || trim($administratorId) === '') {
            throw new DomainException('Extension and administrator are required.');
        }
        $this->pdo->beginTransaction();
        try {
            $query = $this->pdo->prepare('SELECT id, account_id, extension FROM tomfmc_extensions WHERE id = :id FOR UPDATE');
            $query->execute([':id' => $extensionId]);
            $row = $query->fetch(PDO::FETCH_ASSOC);
            if (!$row) throw new DomainException('Extension assignment not found.');

            $delete = $this->pdo->prepare('DELETE FROM tomfmc_extensions WHERE id = :id');
            $delete->execute([':id' => $extensionId]);
            $this->audit($administratorId, 'extension_unassigned', 'account', (int)$row['account_id'], 'Unassigned extension ' . $row['extension']);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    private function assignExtensions(int $accountId, array $extensions): void
    {
        $insert = $this->pdo->prepare(
            'INSERT INTO tomfmc_extensions (account_id, extension, created_at)
             VALUES (:account, :extension, UTC_TIMESTAMP())'
        );
        foreach ($extensions as $extension) {
            $insert->execute([':account' => $accountId, ':extension' => $extension]);
        }
    }

    private function normaliseExtensions(array $extensions): array
    {
        $clean = [];
        foreach ($extensions as $extension) {
            $extension = trim((string)$extension);
            if ($extension === '') continue;
            if (!preg_match('/^[0-9A-Za-z*#._+-]{1,40}$/', $extension)) {
                throw new DomainException('Extension contains unsupported characters.');
            }
            $clean[] = $extension;
        }
        return array_values(array_unique($clean));
    }

    private function audit(string $actor, string $action, string $type, int $id, string $details): void
    {
        $query = $this->pdo->prepare(
            'INSERT INTO tomfmc_audit (administrator_id, action, entity_type, entity_id, details, created_at)
             VALUES (:actor, :action, :type, :id, :details, UTC_TIMESTAMP())'
        );
        $query->execute([':actor' => $actor, ':action' => $action, ':type' => $type, ':id' => (string)$id, ':details' => $details]);
    }
}
