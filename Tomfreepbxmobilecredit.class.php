<?php
/**
 * Tom FreePBX Mobile Credit administration controller.
 */
namespace FreePBX\modules;

use FreePBX_Helpers;
use BMO;
use PDO;
use TomFMC\Billing\Money;
use TomFMC\Billing\CustomerService;
use TomFMC\Billing\AccountService;
use TomFMC\Billing\PlanService;
use TomFMC\Billing\SubscriptionService;
use TomFMC\Billing\ManualPaymentService;
use TomFMC\Billing\InvoiceService;
use TomFMC\Billing\CustomerPortalService;
use TomFMC\Billing\CallAuthorizationService;
use TomFMC\Billing\TopUpVoucherService;
use Throwable;

#[\AllowDynamicProperties]
class Tomfreepbxmobilecredit extends FreePBX_Helpers implements BMO
{
    private PDO $db;

    public function __construct($freepbx = null)
    {
        if ($freepbx === null) {
            throw new \RuntimeException('FreePBX object was not provided.');
        }
        $this->FreePBX = $freepbx;
        $this->db = $freepbx->Database;
        require_once __DIR__ . '/lib/bootstrap.php';
    }

    public function install() {}
    public function uninstall() {}
    public function backup() { return ['schema_version' => 6]; }
    public function restore($backup) {}

    public static function myConfigPageInits()
    {
        return ['tomfreepbxmobilecredit'];
    }

    public function csrfToken(): string
    {
        if (session_status() !== PHP_SESSION_ACTIVE) @session_start();
        if (empty($_SESSION['_tomfmc_csrf'])) {
            $_SESSION['_tomfmc_csrf'] = bin2hex(random_bytes(32));
        }
        return (string)$_SESSION['_tomfmc_csrf'];
    }

    public function getPageData(): array
    {
        $customers = $this->db->query(
            "SELECT c.id AS customer_id, c.display_name, c.email, c.company_name,
                    a.id AS account_id, a.account_type, a.balance_pence, a.overage_limit_pence, a.status,
                    EXISTS (SELECT 1 FROM tomfmc_portal_users pu WHERE pu.account_id=a.id AND pu.status='active') AS portal_enabled,
                    GROUP_CONCAT(e.extension ORDER BY e.extension SEPARATOR ', ') AS extensions
               FROM tomfmc_customers c
               JOIN tomfmc_accounts a ON a.customer_id = c.id
               LEFT JOIN tomfmc_extensions e ON e.account_id = a.id
              GROUP BY c.id, c.display_name, c.email, c.company_name, a.id, a.account_type, a.balance_pence, a.overage_limit_pence, a.status
              ORDER BY c.display_name"
        )->fetchAll(PDO::FETCH_ASSOC);

        $rates = $this->db->query("SELECT prefix,destination_class,rate_pence_per_minute,connection_fee_pence,billing_increment_seconds,effective_from,effective_until,status FROM tomfmc_rates ORDER BY prefix,effective_from DESC")->fetchAll(PDO::FETCH_ASSOC);
        $plans = $this->db->query("SELECT * FROM tomfmc_plans WHERE status IN ('active','draft') ORDER BY plan_code, version DESC")->fetchAll(PDO::FETCH_ASSOC);
        $subscriptions = $this->db->query(
            "SELECT s.*, c.display_name, p.plan_name, p.plan_type, p.price_pence
               FROM tomfmc_subscriptions s
               JOIN tomfmc_accounts a ON a.id = s.account_id
               JOIN tomfmc_customers c ON c.id = a.customer_id
               JOIN tomfmc_plans p ON p.id = s.plan_id
              ORDER BY s.next_billing_date"
        )->fetchAll(PDO::FETCH_ASSOC);
        $payments = $this->db->query(
            "SELECT p.*, c.display_name, a.id AS account_id
               FROM tomfmc_payments p
               JOIN tomfmc_accounts a ON a.id = p.account_id
               JOIN tomfmc_customers c ON c.id = a.customer_id
              WHERE p.status = 'pending'
              ORDER BY p.created_at"
        )->fetchAll(PDO::FETCH_ASSOC);
        $invoices = $this->db->query(
            "SELECT i.*, c.display_name
               FROM tomfmc_invoices i
               JOIN tomfmc_accounts a ON a.id = i.account_id
               JOIN tomfmc_customers c ON c.id = a.customer_id
              ORDER BY i.created_at DESC LIMIT 100"
        )->fetchAll(PDO::FETCH_ASSOC);

        $statement = [];
        if (!empty($_GET['statement_account'])) {
            $statement = (new InvoiceService($this->db))->statement(
                (int)$_GET['statement_account'],
                (string)($_GET['from'] ?? gmdate('Y-m-01')),
                (string)($_GET['to'] ?? gmdate('Y-m-d'))
            );
        }
        $invoiceDetail = null;
        if (!empty($_GET['invoice_view'])) {
            $invoiceDetail = (new InvoiceService($this->db))->getInvoice((int)$_GET['invoice_view']);
        }
        return compact('customers', 'plans', 'subscriptions', 'payments', 'invoices', 'statement', 'invoiceDetail', 'rates');
    }

    public function doConfigPageInit($page): void
    {
        if ($page !== 'tomfreepbxmobilecredit' || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') return;
        if (session_status() !== PHP_SESSION_ACTIVE) @session_start();

        $token = (string)($_POST['_tomfmc_csrf'] ?? '');
        $expected = (string)($_SESSION['_tomfmc_csrf'] ?? '');
        if ($expected === '' || !hash_equals($expected, $token)) {
            $this->flash('error', 'Security token expired. Refresh the page and try again.');
            return;
        }

        $actor = $this->administratorIdentity();
        $action = (string)($_POST['tomfmc_action'] ?? '');

        try {
            switch ($action) {
                case 'create_customer':
                    $extensions = preg_split('/[\s,]+/', trim((string)($_POST['extensions'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
                    (new CustomerService($this->db))->create([
                        'display_name' => $_POST['display_name'] ?? '',
                        'email' => $_POST['email'] ?? '',
                        'company_name' => $_POST['company_name'] ?? '',
                        'billing_address' => $_POST['billing_address'] ?? '',
                    ], (string)($_POST['account_type'] ?? 'payg'), $extensions, $actor);
                    $this->flash('success', 'Customer and billing account created.');
                    break;

                case 'create_portal_login':
                    (new CustomerPortalService($this->db))->createLogin(
                        (int)($_POST['account_id'] ?? 0), (string)($_POST['email'] ?? ''),
                        (string)($_POST['password'] ?? ''), $actor
                    );
                    $this->flash('success', 'Customer portal login created. Share the temporary password securely.');
                    break;

                case 'assign_extension':
                    (new CustomerService($this->db))->assignExtension((int)($_POST['account_id'] ?? 0), (string)($_POST['extension'] ?? ''), $actor);
                    $this->flash('success', 'Extension assigned.');
                    break;

                case 'adjust_balance':
                    $raw = trim((string)($_POST['amount'] ?? ''));
                    if (!preg_match('/^-?(?:0|[1-9][0-9]*)(?:\\.[0-9]{1,2})?$/', $raw)) throw new \DomainException('Enter a valid GBP adjustment, optionally prefixed with a minus sign.');
                    $negative = str_starts_with($raw, '-');
                    $amount = Money::poundsToPence(ltrim($raw, '-'));
                    $balance = (new AccountService($this->db))->adjustBalance(
                        (int)($_POST['account_id'] ?? 0), $negative ? -$amount : $amount,
                        (string)($_POST['reason'] ?? ''), $actor
                    );
                    $this->flash('success', 'Balance updated to ' . Money::formatPence($balance) . '.');
                    break;

                case 'submit_manual_payment':
                    $amount = Money::poundsToPence((string)($_POST['amount'] ?? '0'));
                    (new ManualPaymentService($this->db))->recordPending(
                        (int)($_POST['account_id'] ?? 0), $amount,
                        (string)($_POST['reference'] ?? ''), (string)($_POST['notes'] ?? ''), $actor
                    );
                    $this->flash('success', 'Manual payment recorded as pending approval. It has not been credited yet.');
                    break;

                case 'approve_payment':
                    (new ManualPaymentService($this->db))->approve((int)($_POST['payment_id'] ?? 0), $actor);
                    $this->flash('success', 'Payment approved and PAYG credit posted.');
                    break;

                case 'reject_payment':
                    (new ManualPaymentService($this->db))->reject((int)($_POST['payment_id'] ?? 0), $actor, (string)($_POST['reason'] ?? ''));
                    $this->flash('success', 'Payment rejected.');
                    break;


                case 'set_overage_limit':
                    (new CallAuthorizationService($this->db))->setOverageLimit(
                        (int)($_POST['account_id'] ?? 0),
                        Money::poundsToPence((string)($_POST['overage_limit'] ?? '0')),
                        $actor
                    );
                    $this->flash('success', 'Monthly contract overage spending limit updated. £0.00 disables overage.');
                    break;

                case 'issue_topup_voucher':
                    $pin = (new TopUpVoucherService($this->db))->issue(
                        (int)($_POST['account_id'] ?? 0),
                        Money::poundsToPence((string)($_POST['voucher_amount'] ?? '0')),
                        $actor
                    );
                    $this->flash('success', 'Voucher issued. Display this PIN once and deliver it securely: '.$pin);
                    break;

                case 'save_rate':
                    (new CallAuthorizationService($this->db))->saveRate(
                        (string)($_POST['prefix'] ?? ''), (string)($_POST['destination_class'] ?? ''),
                        Money::poundsToPence((string)($_POST['rate_per_minute'] ?? '0')),
                        Money::poundsToPence((string)($_POST['connection_fee'] ?? '0')),
                        (int)($_POST['billing_increment_seconds'] ?? 60),
                        (string)($_POST['effective_from'] ?? gmdate('Y-m-d')),
                        (isset($_POST['effective_until']) && $_POST['effective_until'] !== '' ? (string)$_POST['effective_until'] : null),
                        $actor
                    );
                    $this->flash('success', 'New tariff version scheduled. Existing calls retain their reserved tariff snapshot.');
                    break;

                case 'create_plan':
                    $destinations = array_values(array_filter(array_map('trim', explode(',', (string)($_POST['included_destinations'] ?? '')))));
                    (new PlanService($this->db))->create([
                        'plan_code' => $_POST['plan_code'] ?? '',
                        'plan_name' => $_POST['plan_name'] ?? '',
                        'plan_type' => $_POST['plan_type'] ?? '',
                        'price_pence' => Money::poundsToPence((string)($_POST['price'] ?? '0')),
                        'included_minutes' => $_POST['included_minutes'] ?? null,
                        'included_destinations' => $destinations,
                        'billing_increment_seconds' => $_POST['billing_increment_seconds'] ?? 60,
                        'overage_rate_pence_per_minute' => isset($_POST['overage_rate']) && $_POST['overage_rate'] !== '' ? Money::poundsToPence((string)$_POST['overage_rate']) : null,
                        'connection_fee_pence' => Money::poundsToPence((string)($_POST['connection_fee'] ?? '0')),
                    ], $actor);
                    $this->flash('success', 'Plan saved as a draft. Activate it after reviewing its destinations and prices.');
                    break;

                case 'revise_plan':
                    $destinations = array_values(array_filter(array_map('trim', explode(',', (string)($_POST['included_destinations'] ?? '')))));
                    (new PlanService($this->db))->createRevision((int)($_POST['plan_id'] ?? 0), [
                        'plan_name' => $_POST['plan_name'] ?? '',
                        'plan_type' => $_POST['plan_type'] ?? '',
                        'price_pence' => Money::poundsToPence((string)($_POST['price'] ?? '0')),
                        'included_minutes' => $_POST['included_minutes'] ?? null,
                        'included_destinations' => $destinations,
                        'billing_increment_seconds' => $_POST['billing_increment_seconds'] ?? 60,
                        'overage_rate_pence_per_minute' => isset($_POST['overage_rate']) && $_POST['overage_rate'] !== '' ? Money::poundsToPence((string)$_POST['overage_rate']) : null,
                        'connection_fee_pence' => Money::poundsToPence((string)($_POST['connection_fee'] ?? '0')),
                    ], $actor);
                    $this->flash('success', 'A new draft plan version was created. Existing subscriptions remain on their original version.');
                    break;

                case 'activate_plan':
                    (new PlanService($this->db))->setStatus((int)($_POST['plan_id'] ?? 0), 'active', $actor);
                    $this->flash('success', 'Plan activated.');
                    break;

                case 'create_subscription':
                    $id = (new SubscriptionService($this->db))->create(
                        (int)($_POST['account_id'] ?? 0), (int)($_POST['plan_id'] ?? 0),
                        (string)($_POST['start_date'] ?? ''), $actor
                    );
                    (new InvoiceService($this->db))->createForSubscription($id, $actor);
                    $this->flash('success', 'Subscription created and a draft invoice generated.');
                    break;

                case 'create_overage_invoice':
                    $invoiceId = (new InvoiceService($this->db))->createOverageInvoiceForPeriod(
                        (int)($_POST['subscription_id'] ?? 0),
                        (string)($_POST['period_start'] ?? ''),
                        (string)($_POST['period_end'] ?? ''),
                        $actor
                    );
                    $this->flash('success', 'Draft contract overage invoice #'.$invoiceId.' created. Review tax before issuing.');
                    break;

                case 'generate_invoice':
                    (new InvoiceService($this->db))->createForSubscription((int)($_POST['subscription_id'] ?? 0), $actor);
                    $this->flash('success', 'Draft invoice generated for the pending subscription period.');
                    break;

                case 'renew_subscription':
                    $id = (int)($_POST['subscription_id'] ?? 0);
                    (new SubscriptionService($this->db))->prepareRenewal($id, $actor);
                    (new InvoiceService($this->db))->createForSubscription($id, $actor);
                    $this->flash('success', 'Renewal period prepared and draft invoice generated. No payment has been collected.');
                    break;

                case 'cancel_subscription':
                    (new SubscriptionService($this->db))->cancel((int)($_POST['subscription_id'] ?? 0), $actor);
                    $this->flash('success', 'Subscription cancelled.');
                    break;

                case 'issue_invoice':
                    $rate = $this->percentageToBasisPoints((string)($_POST['tax_rate'] ?? '0'));
                    (new InvoiceService($this->db))->issue((int)($_POST['invoice_id'] ?? 0), $rate, $actor);
                    $this->flash('success', 'Invoice issued.');
                    break;

                case 'mark_invoice_paid':
                    (new InvoiceService($this->db))->markPaidManually(
                        (int)($_POST['invoice_id'] ?? 0), (string)($_POST['reference'] ?? ''), $actor
                    );
                    $this->flash('success', 'Invoice marked as manually paid. Any pending subscription has been activated.');
                    break;

                default:
                    throw new \DomainException('Unknown billing action.');
            }
        } catch (Throwable $exception) {
            $this->flash('error', $exception->getMessage());
        }

        header('Location: config.php?display=tomfreepbxmobilecredit');
        exit;
    }

    public function getFlash(): ?array
    {
        if (session_status() !== PHP_SESSION_ACTIVE) @session_start();
        $flash = $_SESSION['_tomfmc_flash'] ?? null;
        unset($_SESSION['_tomfmc_flash']);
        return is_array($flash) ? $flash : null;
    }

    private function flash(string $type, string $message): void
    {
        $_SESSION['_tomfmc_flash'] = ['type' => $type, 'message' => $message];
    }

    private function administratorIdentity(): string
    {
        $user = $_SESSION['AMP_user'] ?? null;
        if (is_object($user)) {
            foreach (['username', 'name'] as $property) {
                if (isset($user->{$property}) && is_string($user->{$property}) && $user->{$property} !== '') {
                    return substr($user->{$property}, 0, 190);
                }
            }
        }
        return 'freepbx-admin';
    }

    private function percentageToBasisPoints(string $value): int
    {
        if (!preg_match('/^(?:0|[1-9][0-9]?)(?:\.[0-9]{1,2})?$/', $value)) {
            throw new \DomainException('Tax rate must be a percentage such as 0, 5 or 20.00.');
        }
        return (int)round(((float)$value) * 100);
    }
}
