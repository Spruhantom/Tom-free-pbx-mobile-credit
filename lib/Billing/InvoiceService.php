<?php
declare(strict_types=1);

namespace TomFMC\Billing;

use DomainException;
use PDO;
use Throwable;

final class InvoiceService
{
    public function __construct(private readonly PDO $pdo) {}

    public function createForSubscription(int $subscriptionId, string $administratorId): int
    {
        $this->pdo->beginTransaction();
        try {
            $query = $this->pdo->prepare(
                'SELECT s.id, s.account_id, s.plan_id, s.period_start, s.period_end,
                        p.plan_name, p.price_pence
                   FROM tomfmc_subscriptions s
                   JOIN tomfmc_plans p ON p.id = s.plan_id
                  WHERE s.id = :id
                  FOR UPDATE'
            );
            $query->execute([':id' => $subscriptionId]);
            $row = $query->fetch(PDO::FETCH_ASSOC);
            if (!$row) throw new DomainException('Subscription not found.');
            $state = $this->pdo->prepare("SELECT status FROM tomfmc_subscriptions WHERE id = :id");
            $state->execute([':id' => $subscriptionId]);
            if ($state->fetchColumn() !== 'pending_payment') {
                throw new DomainException('Invoices can only be generated for a subscription awaiting payment.');
            }

            $existing = $this->pdo->prepare("SELECT id FROM tomfmc_invoices WHERE subscription_id = :id AND invoice_type='subscription' AND period_start = :start AND period_end = :end");
            $existing->execute([':id' => $subscriptionId, ':start' => $row['period_start'], ':end' => $row['period_end']]);
            if ($existing->fetch(PDO::FETCH_ASSOC)) throw new DomainException('An invoice already exists for this subscription period.');

            $number = 'TMC-' . gmdate('Y') . '-' . strtoupper(bin2hex(random_bytes(4)));
            $insert = $this->pdo->prepare(
                "INSERT INTO tomfmc_invoices
                    (invoice_number, account_id, subscription_id, invoice_type, period_start, period_end,
                     subtotal_pence, tax_pence, total_pence, status, issued_at, due_at, created_at)
                 VALUES (:number, :account, :subscription, 'subscription', :start, :end, :subtotal, 0, :total,
                         'draft', NULL, :due, UTC_TIMESTAMP())"
            );
            $insert->execute([
                ':number' => $number, ':account' => $row['account_id'], ':subscription' => $subscriptionId,
                ':start' => $row['period_start'], ':end' => $row['period_end'],
                ':subtotal' => $row['price_pence'], ':total' => $row['price_pence'],
                ':due' => $row['period_start'],
            ]);
            $invoiceId = (int)$this->pdo->lastInsertId();

            $line = $this->pdo->prepare(
                'INSERT INTO tomfmc_invoice_lines (invoice_id, description, quantity, unit_amount_pence, line_total_pence)
                 VALUES (:invoice, :description, 1, :unit, :total)'
            );
            $line->execute([
                ':invoice' => $invoiceId, ':description' => 'Monthly subscription: ' . $row['plan_name'],
                ':unit' => $row['price_pence'], ':total' => $row['price_pence'],
            ]);

            $audit = $this->pdo->prepare(
                "INSERT INTO tomfmc_audit (administrator_id, action, entity_type, entity_id, details, created_at)
                 VALUES (:actor, 'invoice_draft_created', 'invoice', :id, :details, UTC_TIMESTAMP())"
            );
            $audit->execute([':actor' => $administratorId, ':id' => (string)$invoiceId, ':details' => $number]);
            $this->pdo->commit();
            return $invoiceId;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }


    /**
     * Create a separate invoice for settled call overage after the subscription period ends.
     * Unsettled reservations block invoicing so late CDR settlement cannot be silently omitted.
     */
    public function createOverageInvoiceForPeriod(int $subscriptionId, string $periodStart, string $periodEnd, string $administratorId): int
    {
        $start = \\DateTimeImmutable::createFromFormat('!Y-m-d', $periodStart);
        $end = \\DateTimeImmutable::createFromFormat('!Y-m-d', $periodEnd);
        if (!$start || !$end || $start > $end || $end >= new \\DateTimeImmutable('today', new \\DateTimeZone('UTC'))) {
            throw new DomainException('Overage invoices can only be created for a completed subscription period.');
        }

        $this->pdo->beginTransaction();
        try {
            $subQuery = $this->pdo->prepare("SELECT s.account_id,s.period_start,s.period_end,p.plan_name
                FROM tomfmc_subscriptions s JOIN tomfmc_plans p ON p.id=s.plan_id WHERE s.id=:id FOR UPDATE");
            $subQuery->execute([':id' => $subscriptionId]);
            $subscription = $subQuery->fetch(PDO::FETCH_ASSOC);
            if (!$subscription) throw new DomainException('Subscription not found.');
            $periodCheck = $this->pdo->prepare("SELECT id FROM tomfmc_overage_usage
                WHERE subscription_id=:id AND period_start=:start AND period_end=:end");
            $periodCheck->execute([':id'=>$subscriptionId, ':start'=>$periodStart, ':end'=>$periodEnd]);
            if (!$periodCheck->fetchColumn()) throw new DomainException('No overage activity exists for that subscription period.');

            $existing = $this->pdo->prepare("SELECT id FROM tomfmc_invoices
                WHERE subscription_id=:id AND invoice_type='overage' AND period_start=:start AND period_end=:end");
            $existing->execute([':id' => $subscriptionId, ':start' => $periodStart, ':end' => $periodEnd]);
            if ($existing->fetchColumn()) throw new DomainException('An overage invoice already exists for this period.');

            $pending = $this->pdo->prepare("SELECT COUNT(*) FROM tomfmc_call_reservations
                WHERE subscription_id=:id AND billing_type='contract_overage' AND state='authorised'
                  AND created_at >= :start AND created_at < DATE_ADD(:end, INTERVAL 1 DAY)");
            $pending->execute([':id' => $subscriptionId, ':start' => $periodStart.' 00:00:00', ':end' => $periodEnd.' 00:00:00']);
            if ((int)$pending->fetchColumn() > 0) throw new DomainException('Unsettled calls remain in this period. Wait for CDR settlement before invoicing.');

            $usage = $this->pdo->prepare("SELECT COUNT(*) AS call_count, COALESCE(SUM(charge_pence),0) AS total_pence
                FROM tomfmc_call_usage WHERE subscription_id=:id AND rating_status='rated'
                  AND charge_pence>0 AND started_at >= :start AND started_at < DATE_ADD(:end, INTERVAL 1 DAY)");
            $usage->execute([':id' => $subscriptionId, ':start' => $periodStart.' 00:00:00', ':end' => $periodEnd.' 00:00:00']);
            $totals = $usage->fetch(PDO::FETCH_ASSOC);
            $total = (int)$totals['total_pence'];
            if ($total < 1) throw new DomainException('There are no settled contract overage charges for this period.');

            $number = 'TMC-OVR-' . gmdate('Y') . '-' . strtoupper(bin2hex(random_bytes(4)));
            $insert = $this->pdo->prepare("INSERT INTO tomfmc_invoices
                (invoice_number,account_id,subscription_id,invoice_type,period_start,period_end,
                 subtotal_pence,tax_pence,total_pence,status,issued_at,due_at,created_at)
                VALUES (:number,:account,:subscription,'overage',:start,:end,:subtotal,0,:total,'draft',NULL,:due,UTC_TIMESTAMP())");
            $insert->execute([
                ':number'=>$number, ':account'=>$subscription['account_id'], ':subscription'=>$subscriptionId,
                ':start'=>$periodStart, ':end'=>$periodEnd, ':subtotal'=>$total, ':total'=>$total, ':due'=>gmdate('Y-m-d'),
            ]);
            $invoiceId=(int)$this->pdo->lastInsertId();
            $line=$this->pdo->prepare("INSERT INTO tomfmc_invoice_lines
                (invoice_id,description,quantity,unit_amount_pence,line_total_pence)
                VALUES (:invoice,:description,1,:unit,:total)");
            $line->execute([
                ':invoice'=>$invoiceId,
                ':description'=>'Contract call overage: '.$subscription['plan_name'].' ('.(int)$totals['call_count'].' rated calls)',
                ':unit'=>$total, ':total'=>$total,
            ]);
            $this->audit($administratorId,'overage_invoice_draft_created',$invoiceId,$number.'; period '.$periodStart.' to '.$periodEnd);
            $this->pdo->commit();
            return $invoiceId;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    public function issue(int $invoiceId, int $taxRateBasisPoints, string $administratorId): void
    {
        if ($taxRateBasisPoints < 0 || $taxRateBasisPoints > 10000) {
            throw new DomainException('Tax rate must be between 0 and 100 percent.');
        }
        $this->pdo->beginTransaction();
        try {
            $query = $this->pdo->prepare("SELECT subtotal_pence, status FROM tomfmc_invoices WHERE id = :id FOR UPDATE");
            $query->execute([':id' => $invoiceId]);
            $invoice = $query->fetch(PDO::FETCH_ASSOC);
            if (!$invoice || $invoice['status'] !== 'draft') throw new DomainException('Only draft invoices can be issued.');
            $subtotal = (int)$invoice['subtotal_pence'];
            $tax = intdiv(($subtotal * $taxRateBasisPoints) + 5000, 10000);
            $update = $this->pdo->prepare("UPDATE tomfmc_invoices SET tax_rate_basis_points = :rate, tax_pence = :tax, total_pence = :total, status = 'issued', issued_at = UTC_TIMESTAMP() WHERE id = :id AND status = 'draft'");
            $update->execute([':rate' => $taxRateBasisPoints, ':tax' => $tax, ':total' => $subtotal + $tax, ':id' => $invoiceId]);
            if ($update->rowCount() !== 1) throw new DomainException('Invoice changed while issuing.');
            $this->audit($administratorId, 'invoice_issued', $invoiceId, 'Tax rate ' . $taxRateBasisPoints . ' basis points');
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    public function markPaidManually(int $invoiceId, string $reference, string $administratorId): void
    {
        if (trim($reference) === '') throw new DomainException('Record the manual payment reference.');
        $this->pdo->beginTransaction();
        try {
            $query = $this->pdo->prepare("SELECT id, status FROM tomfmc_invoices WHERE id = :id FOR UPDATE");
            $query->execute([':id' => $invoiceId]);
            $invoice = $query->fetch(PDO::FETCH_ASSOC);
            if (!$invoice || !in_array($invoice['status'], ['issued','overdue'], true)) throw new DomainException('Only issued or overdue invoices can be marked paid.');

            $update = $this->pdo->prepare(
                "UPDATE tomfmc_invoices SET status = 'paid', paid_at = UTC_TIMESTAMP(),
                        payment_reference = :reference WHERE id = :id AND status IN ('issued','overdue')"
            );
            $update->execute([':reference' => $reference, ':id' => $invoiceId]);
            if ($update->rowCount() !== 1) throw new DomainException('Invoice payment status changed concurrently.');

            $activate = $this->pdo->prepare("UPDATE tomfmc_subscriptions SET status = 'active', updated_at = UTC_TIMESTAMP() WHERE id = (SELECT subscription_id FROM tomfmc_invoices WHERE id = :id) AND status = 'pending_payment'");
            $activate->execute([':id' => $invoiceId]);

            $audit = $this->pdo->prepare(
                "INSERT INTO tomfmc_audit (administrator_id, action, entity_type, entity_id, details, created_at)
                 VALUES (:actor, 'invoice_marked_paid', 'invoice', :id, :details, UTC_TIMESTAMP())"
            );
            $audit->execute([':actor' => $administratorId, ':id' => (string)$invoiceId, ':details' => $reference]);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    private function audit(string $actor, string $action, int $id, string $details): void
    {
        $q = $this->pdo->prepare('INSERT INTO tomfmc_audit (administrator_id, action, entity_type, entity_id, details, created_at) VALUES (:actor, :action, \'invoice\', :id, :details, UTC_TIMESTAMP())');
        $q->execute([':actor' => $actor, ':action' => $action, ':id' => (string)$id, ':details' => $details]);
    }

    public function getInvoice(int $invoiceId): ?array
    {
        $query = $this->pdo->prepare(
            'SELECT i.*, c.display_name, c.company_name, c.email, c.billing_address
               FROM tomfmc_invoices i
               JOIN tomfmc_accounts a ON a.id = i.account_id
               JOIN tomfmc_customers c ON c.id = a.customer_id
              WHERE i.id = :id'
        );
        $query->execute([':id' => $invoiceId]);
        $invoice = $query->fetch(PDO::FETCH_ASSOC);
        if (!$invoice) return null;

        $lines = $this->pdo->prepare('SELECT description, quantity, unit_amount_pence, line_total_pence FROM tomfmc_invoice_lines WHERE invoice_id = :id ORDER BY id');
        $lines->execute([':id' => $invoiceId]);
        $invoice['lines'] = $lines->fetchAll(PDO::FETCH_ASSOC);
        return $invoice;
    }

    public function statement(int $accountId, string $from, string $to): array
    {
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $from);
        $end = \DateTimeImmutable::createFromFormat('!Y-m-d', $to);
        if (!$start || !$end || $start > $end || $end->diff($start)->days > 3660) {
            throw new DomainException('Statement date range is invalid or too long.');
        }

        $ledger = $this->pdo->prepare(
            "SELECT entry_date, entry_type, description, amount_pence, balance_after_pence FROM (
                SELECT created_at AS entry_date, entry_type, description, amount_pence, balance_after_pence
                  FROM tomfmc_ledger
                 WHERE account_id = :ledger_account AND created_at >= :ledger_start AND created_at < DATE_ADD(:ledger_end, INTERVAL 1 DAY)
                UNION ALL
                SELECT issued_at AS entry_date, 'invoice_charge' AS entry_type,
                       CONCAT('Invoice ', invoice_number) AS description,
                       -total_pence AS amount_pence, NULL AS balance_after_pence
                  FROM tomfmc_invoices
                 WHERE account_id = :charge_account AND status IN ('issued','paid','overdue')
                   AND issued_at >= :charge_start AND issued_at < DATE_ADD(:charge_end, INTERVAL 1 DAY)
                UNION ALL
                SELECT paid_at AS entry_date, 'invoice_payment' AS entry_type,
                       CONCAT('Payment received for ', invoice_number) AS description,
                       total_pence AS amount_pence, NULL AS balance_after_pence
                  FROM tomfmc_invoices
                 WHERE account_id = :paid_account AND status = 'paid'
                   AND paid_at >= :paid_start AND paid_at < DATE_ADD(:paid_end, INTERVAL 1 DAY)
            ) statement_rows ORDER BY entry_date"
        );
        $ledger->execute([
            ':ledger_account' => $accountId, ':ledger_start' => $from . ' 00:00:00', ':ledger_end' => $to . ' 00:00:00',
            ':charge_account' => $accountId, ':charge_start' => $from . ' 00:00:00', ':charge_end' => $to . ' 00:00:00',
            ':paid_account' => $accountId, ':paid_start' => $from . ' 00:00:00', ':paid_end' => $to . ' 00:00:00',
        ]);
        return $ledger->fetchAll(PDO::FETCH_ASSOC);
    }
}
