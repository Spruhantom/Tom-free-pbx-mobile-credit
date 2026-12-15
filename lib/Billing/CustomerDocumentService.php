<?php
declare(strict_types=1);

namespace TomFMC\Billing;

use DomainException;
use PDO;

final class CustomerDocumentService
{
    public function __construct(private readonly PDO $pdo) {}

    public function invoicePdf(int $userId, int $invoiceId): string
    {
        $q = $this->pdo->prepare('SELECT i.*,c.display_name,c.company_name,c.email,c.billing_address FROM tomfmc_invoices i JOIN tomfmc_accounts a ON a.id=i.account_id JOIN tomfmc_customers c ON c.id=a.customer_id JOIN tomfmc_portal_users u ON u.account_id=a.id WHERE u.id=:user AND i.id=:invoice AND u.status=\'active\'');
        $q->execute([':user' => $userId, ':invoice' => $invoiceId]);
        $invoice = $q->fetch(PDO::FETCH_ASSOC);
        if (!$invoice || !in_array($invoice['status'], ['issued','paid','overdue'], true)) throw new DomainException('Invoice is unavailable.');
        $lines = $this->pdo->prepare('SELECT description,quantity,unit_amount_pence,line_total_pence FROM tomfmc_invoice_lines WHERE invoice_id=:id ORDER BY id');
        $lines->execute([':id' => $invoiceId]);
        $rows = [
            'Invoice: ' . $invoice['invoice_number'],
            'Customer: ' . $invoice['display_name'],
            'Company: ' . ($invoice['company_name'] ?: '-'),
            'Email: ' . ($invoice['email'] ?: '-'),
            'Billing address: ' . preg_replace('/\s+/', ', ', (string)$invoice['billing_address']),
            'Issued: ' . ($invoice['issued_at'] ?: '-'),
            'Due: ' . ($invoice['due_at'] ?: '-'),
            'Status: ' . strtoupper($invoice['status']),
            'Service period: ' . ($invoice['period_start'] ?: '-') . ' to ' . ($invoice['period_end'] ?: '-'),
            '',
            'DESCRIPTION | QTY | UNIT | TOTAL',
        ];
        foreach ($lines->fetchAll(PDO::FETCH_ASSOC) as $line) {
            $rows[] = $line['description'] . ' | ' . $line['quantity'] . ' | ' . Money::formatPence((int)$line['unit_amount_pence']) . ' | ' . Money::formatPence((int)$line['line_total_pence']);
        }
        $rows[] = '';
        $rows[] = 'Subtotal: ' . Money::formatPence((int)$invoice['subtotal_pence']);
        $rows[] = 'Tax: ' . ($invoice['tax_pence'] === null ? 'Not calculated' : Money::formatPence((int)$invoice['tax_pence']));
        $rows[] = 'TOTAL: ' . Money::formatPence((int)$invoice['total_pence']);
        if ($invoice['payment_reference']) $rows[] = 'Payment reference: ' . $invoice['payment_reference'];
        return SimplePdf::render('Tom FreePBX Mobile Credit - Invoice', $rows);
    }

    public function statementPdf(int $userId, string $from, string $to): string
    {
        $q = $this->pdo->prepare('SELECT a.id,c.display_name FROM tomfmc_portal_users u JOIN tomfmc_accounts a ON a.id=u.account_id JOIN tomfmc_customers c ON c.id=a.customer_id WHERE u.id=:user AND u.status=\'active\'');
        $q->execute([':user' => $userId]);
        $account = $q->fetch(PDO::FETCH_ASSOC);
        if (!$account) throw new DomainException('Customer account is unavailable.');
        $entries = (new InvoiceService($this->pdo))->statement((int)$account['id'], $from, $to);
        $rows = ['Customer: ' . $account['display_name'], 'Period: ' . $from . ' to ' . $to, '', 'DATE | TYPE | DESCRIPTION | AMOUNT | BALANCE'];
        foreach ($entries as $entry) {
            $rows[] = substr((string)$entry['entry_date'],0,10) . ' | ' . $entry['entry_type'] . ' | ' . $entry['description'] . ' | ' . Money::formatPence((int)$entry['amount_pence']) . ' | ' . ($entry['balance_after_pence'] === null ? '-' : Money::formatPence((int)$entry['balance_after_pence']));
        }
        return SimplePdf::render('Tom FreePBX Mobile Credit - Account Statement', $rows);
    }
}
