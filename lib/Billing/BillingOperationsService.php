<?php
declare(strict_types=1);

namespace TomFMC\Billing;

use PDO;

/** Daily, idempotent renewal and overdue-invoice notification worker. */
final class BillingOperationsService
{
    public function __construct(private readonly PDO $pdo) {}

    public function runDaily(string $fromAddress): array
    {
        if (!filter_var($fromAddress,FILTER_VALIDATE_EMAIL)) throw new \InvalidArgumentException('A valid billing sender address is required.');
        $this->pdo->exec("UPDATE tomfmc_invoices SET status='overdue' WHERE status='issued' AND due_at < UTC_DATE()");
        $renewals = $this->pdo->query("SELECT s.id,s.next_billing_date,p.plan_name,c.display_name,c.email
            FROM tomfmc_subscriptions s JOIN tomfmc_plans p ON p.id=s.plan_id
            JOIN tomfmc_accounts a ON a.id=s.account_id JOIN tomfmc_customers c ON c.id=a.customer_id
            WHERE s.status='active' AND s.next_billing_date IN (DATE_ADD(UTC_DATE(),INTERVAL 7 DAY),DATE_ADD(UTC_DATE(),INTERVAL 1 DAY),UTC_DATE()) AND c.email IS NOT NULL AND c.email<>''")->fetchAll(PDO::FETCH_ASSOC);
        $renewalSent=0;
        foreach($renewals as $row) {
            if (!filter_var((string)$row['email'], FILTER_VALIDATE_EMAIL)) continue;
            $days=(int)((new \DateTimeImmutable('today'))->diff(new \DateTimeImmutable($row['next_billing_date']))->format('%r%a'));
            $label=$days===0?'today':($days===1?'tomorrow':'in 7 days');
            $key='renewal:'.$row['id'].':'.$row['next_billing_date'];
            $subject='Your telephone package renews '.$label;
            $body="Hello {$row['display_name']},\n\nYour {$row['plan_name']} package is scheduled to renew {$label} ({$row['next_billing_date']}). Please check your account and arrange payment if required.\n\nThis is a reminder only; no payment has been collected.\n";
            if($this->sendOnce($key,(int)$row['id'],null,'renewal',$row['email'],$subject,$body,$fromAddress)) $renewalSent++;
        }

        $overdue=$this->pdo->query("SELECT i.id,i.invoice_number,i.total_pence,i.due_at,a.id AS account_id,c.display_name,c.email
            FROM tomfmc_invoices i JOIN tomfmc_accounts a ON a.id=i.account_id JOIN tomfmc_customers c ON c.id=a.customer_id
            WHERE i.status='overdue' AND c.email IS NOT NULL AND c.email<>''")->fetchAll(PDO::FETCH_ASSOC);
        $overdueSent=0;
        foreach($overdue as $row) {
            if (!filter_var((string)$row['email'], FILTER_VALIDATE_EMAIL)) continue;
            $days=max(0,(int)(new \DateTimeImmutable($row['due_at']))->diff(new \DateTimeImmutable('today'))->format('%r%a'));
            $slot=(int)floor($days/7);
            $key='overdue:'.$row['id'].':'.$slot;
            $subject='Overdue invoice '.$row['invoice_number'];
            $body="Hello {$row['display_name']},\n\nInvoice {$row['invoice_number']} for ".Money::formatPence((int)$row['total_pence'])." was due on {$row['due_at']} and remains unpaid. Please contact billing if you have already paid or need assistance.\n\nThis reminder does not automatically suspend your telephone service.\n";
            if($this->sendOnce($key,(int)$row['account_id'],(int)$row['id'],'overdue',$row['email'],$subject,$body,$fromAddress)) $overdueSent++;
        }
        return ['renewal_reminders_sent'=>$renewalSent,'overdue_reminders_sent'=>$overdueSent,'overdue_invoices'=>count($overdue)];
    }

    private function sendOnce(string $key,int $accountId,?int $invoiceId,string $type,string $email,string $subject,string $body,string $from): bool
    {
        if (!filter_var($email,FILTER_VALIDATE_EMAIL)) return false;
        $lockName='tfmc-'.substr(hash('sha256',$key),0,59);
        $lock=$this->pdo->prepare('SELECT GET_LOCK(:lock_name,0)');
        $lock->execute([':lock_name'=>$lockName]);
        if ((int)$lock->fetchColumn()!==1) return false;
        try {
            $check=$this->pdo->prepare('SELECT id FROM tomfmc_reminder_log WHERE event_key=:key');
            $check->execute([':key'=>$key]);
            if($check->fetchColumn()) return false;
            $headers='From: '.$from."\r\nContent-Type: text/plain; charset=UTF-8";
            if(!mail($email,$subject,$body,$headers)) return false;
            $insert=$this->pdo->prepare('INSERT IGNORE INTO tomfmc_reminder_log (event_key,account_id,invoice_id,reminder_type,sent_at) VALUES (:key,:account,:invoice,:type,UTC_TIMESTAMP())');
            $insert->execute([':key'=>$key,':account'=>$accountId,':invoice'=>$invoiceId,':type'=>$type]);
            return $insert->rowCount()===1;
        } finally {
            $release=$this->pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
            $release->execute([':lock_name'=>$lockName]);
        }
    }
}
