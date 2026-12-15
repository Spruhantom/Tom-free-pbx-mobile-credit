<?php
declare(strict_types=1);

namespace TomFMC\Billing;

use DomainException;
use PDO;
use Throwable;

/**
 * Customer portal identity and account-scoped read models.
 * Session tokens are random, stored only as SHA-256 hashes, and never exposed in logs.
 */
final class CustomerPortalService
{
    public function __construct(private readonly PDO $pdo) {}

    public function createLogin(int $accountId, string $email, string $password, string $administratorId): int
    {
        $email = strtolower(trim($email));
        $throttle = $this->pdo->prepare('SELECT COUNT(*) FROM tomfmc_portal_login_attempts WHERE successful=0 AND created_at >= DATE_SUB(UTC_TIMESTAMP(),INTERVAL 15 MINUTE) AND (email_hash=:email OR ip_hash=:ip)');
        $throttle->execute([':email'=>hash('sha256',$email),':ip'=>hash('sha256',$ipAddress)]);
        if ((int)$throttle->fetchColumn() >= 10) return null;
        if ($accountId < 1 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 12 || trim($administratorId) === '') {
            throw new DomainException('A valid account, email, administrator and password of at least 12 characters are required.');
        }
        $account = $this->pdo->prepare('SELECT c.email FROM tomfmc_accounts a JOIN tomfmc_customers c ON c.id=a.customer_id WHERE a.id=:id AND a.status=\'active\'');
        $account->execute([':id' => $accountId]);
        $customer = $account->fetch(PDO::FETCH_ASSOC);
        if (!$customer || strtolower((string)$customer['email']) !== $email) {
            throw new DomainException('The email address must match the verified customer billing contact.');
        }
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $insert = $this->pdo->prepare('INSERT INTO tomfmc_portal_users (account_id,email,password_hash,status,created_at,updated_at) VALUES (:account,:email,:hash,\'active\',UTC_TIMESTAMP(),UTC_TIMESTAMP())');
        $insert->execute([':account' => $accountId, ':email' => $email, ':hash' => $hash]);
        $id = (int)$this->pdo->lastInsertId();
        $this->audit($administratorId, 'portal_login_created', $id, 'Account ' . $accountId);
        return $id;
    }

    public function authenticate(string $email, string $password, string $ipAddress): ?array
    {
        $email = strtolower(trim($email));
        $query = $this->pdo->prepare('SELECT id,account_id,email,password_hash FROM tomfmc_portal_users WHERE email=:email AND status=\'active\' LIMIT 1');
        $query->execute([':email' => $email]);
        $user = $query->fetch(PDO::FETCH_ASSOC);
        if (!$user || !password_verify($password, $user['password_hash'])) {
            $this->recordLoginAttempt($email, $ipAddress, false);
            return null;
        }
        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            $update = $this->pdo->prepare('UPDATE tomfmc_portal_users SET password_hash=:hash,updated_at=UTC_TIMESTAMP() WHERE id=:id');
            $update->execute([':hash' => password_hash($password, PASSWORD_DEFAULT), ':id' => $user['id']]);
        }
        $this->recordLoginAttempt($email, $ipAddress, true);
        unset($user['password_hash']);
        return $user;
    }

    public function createSession(int $userId, string $ipAddress, string $userAgent): string
    {
        $token = bin2hex(random_bytes(32));
        $query = $this->pdo->prepare('INSERT INTO tomfmc_portal_sessions (user_id,token_hash,expires_at,ip_address,user_agent,created_at) VALUES (:user,:hash,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 12 HOUR),:ip,:ua,UTC_TIMESTAMP())');
        $query->execute([':user' => $userId, ':hash' => hash('sha256', $token), ':ip' => substr($ipAddress,0,45), ':ua' => substr($userAgent,0,255)]);
        return $token;
    }

    public function sessionUser(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;
        $query = $this->pdo->prepare("SELECT u.id,u.account_id,u.email,c.display_name,a.balance_pence,a.account_type,a.status AS account_status
            FROM tomfmc_portal_sessions s JOIN tomfmc_portal_users u ON u.id=s.user_id
            JOIN tomfmc_accounts a ON a.id=u.account_id JOIN tomfmc_customers c ON c.id=a.customer_id
            WHERE s.token_hash=:hash AND s.expires_at>UTC_TIMESTAMP() AND u.status='active' AND a.status='active' LIMIT 1");
        $query->execute([':hash' => hash('sha256', $token)]);
        return $query->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function revokeSession(string $token): void
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) return;
        $query = $this->pdo->prepare('DELETE FROM tomfmc_portal_sessions WHERE token_hash=:hash');
        $query->execute([':hash' => hash('sha256', $token)]);
    }

    public function dashboard(int $userId): array
    {
        $accountQuery = $this->pdo->prepare('SELECT a.id,a.account_type,a.balance_pence,a.currency,a.status,c.display_name,c.email FROM tomfmc_portal_users u JOIN tomfmc_accounts a ON a.id=u.account_id JOIN tomfmc_customers c ON c.id=a.customer_id WHERE u.id=:user AND u.status=\'active\'');
        $accountQuery->execute([':user' => $userId]);
        $account = $accountQuery->fetch(PDO::FETCH_ASSOC);
        if (!$account) throw new DomainException('Customer account is unavailable.');
        $id = (int)$account['id'];

        $calls = $this->pdo->prepare("SELECT uniqueid,source_extension,destination,destination_class,answered_seconds,charge_pence,started_at,rating_status FROM tomfmc_call_usage WHERE account_id=:account ORDER BY started_at DESC LIMIT 100");
        $calls->execute([':account' => $id]);
        $invoices = $this->pdo->prepare('SELECT id,invoice_number,period_start,period_end,total_pence,status,issued_at,due_at,paid_at FROM tomfmc_invoices WHERE account_id=:account ORDER BY created_at DESC LIMIT 50');
        $invoices->execute([':account' => $id]);
        $ledger = $this->pdo->prepare('SELECT entry_type,description,amount_pence,balance_after_pence,created_at FROM tomfmc_ledger WHERE account_id=:account ORDER BY created_at DESC LIMIT 100');
        $ledger->execute([':account' => $id]);
        $payments = $this->pdo->prepare('SELECT id,amount_pence,status,external_reference,created_at,approved_at FROM tomfmc_payments WHERE account_id=:account ORDER BY created_at DESC LIMIT 25');
        $payments->execute([':account' => $id]);
        $subscriptions = $this->pdo->prepare('SELECT s.id,s.status,s.period_start,s.period_end,s.next_billing_date,p.plan_name FROM tomfmc_subscriptions s JOIN tomfmc_plans p ON p.id=s.plan_id WHERE s.account_id=:account ORDER BY s.id DESC');
        $subscriptions->execute([':account' => $id]);

        return ['account' => $account, 'calls' => $calls->fetchAll(PDO::FETCH_ASSOC), 'invoices' => $invoices->fetchAll(PDO::FETCH_ASSOC), 'ledger' => $ledger->fetchAll(PDO::FETCH_ASSOC), 'subscriptions' => $subscriptions->fetchAll(PDO::FETCH_ASSOC), 'payments' => $payments->fetchAll(PDO::FETCH_ASSOC)];
    }

    public function submitTopupRequest(int $userId, int $amountPence, string $reference, string $notes): int
    {
        if ($amountPence < 100 || $amountPence > 1000000) throw new DomainException('Top-up requests must be between £1 and £10,000.');
        $this->pdo->beginTransaction();
        try {
            $account = $this->pdo->prepare("SELECT a.id FROM tomfmc_portal_users u JOIN tomfmc_accounts a ON a.id=u.account_id WHERE u.id=:user AND u.status='active' AND a.status='active' AND a.account_type='payg' FOR UPDATE");
            $account->execute([':user' => $userId]);
            $row = $account->fetch(PDO::FETCH_ASSOC);
            if (!$row) throw new DomainException('Top-up requests are only available for active PAYG accounts.');
            $insert = $this->pdo->prepare("INSERT INTO tomfmc_payments (account_id,amount_pence,payment_method,status,external_reference,notes,created_at) VALUES (:account,:amount,'manual','pending',:reference,:notes,UTC_TIMESTAMP())");
            $insert->execute([':account' => $row['id'], ':amount' => $amountPence, ':reference' => substr(trim($reference),0,190), ':notes' => 'Customer request: ' . substr(trim($notes),0,1500)]);
            $paymentId = (int)$this->pdo->lastInsertId();
            $this->audit('customer:' . $userId, 'customer_topup_requested', $paymentId, 'Account ' . $row['id'] . '; ' . $amountPence . ' pence');
            $this->pdo->commit();
            return $paymentId;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    private function recordLoginAttempt(string $email, string $ip, bool $success): void
    {
        $q = $this->pdo->prepare('INSERT INTO tomfmc_portal_login_attempts (email_hash,ip_hash,successful,created_at) VALUES (:email,:ip,:success,UTC_TIMESTAMP())');
        $q->execute([':email' => hash('sha256', strtolower($email)), ':ip' => hash('sha256', $ip), ':success' => $success ? 1 : 0]);
        $prune = $this->pdo->prepare('DELETE FROM tomfmc_portal_login_attempts WHERE created_at < DATE_SUB(UTC_TIMESTAMP(),INTERVAL 30 DAY)');
        $prune->execute();
    }

    private function audit(string $actor, string $action, int $id, string $details): void
    {
        $q = $this->pdo->prepare('INSERT INTO tomfmc_audit (administrator_id,action,entity_type,entity_id,details,created_at) VALUES (:actor,:action,\'portal\',:id,:details,UTC_TIMESTAMP())');
        $q->execute([':actor' => $actor, ':action' => $action, ':id' => (string)$id, ':details' => $details]);
    }
}
