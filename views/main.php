<?php
if (!defined('FREEPBX_IS_AUTH')) {
    die('No direct script access allowed');
}
$freepbx = \FreePBX::create();
$controller = new \FreePBX\modules\Tomfreepbxmobilecredit($freepbx);
$data = $controller->getPageData();
$csrf = $controller->csrfToken();
$flash = $controller->getFlash();
$statement = $data['statement'] ?? [];
$e = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
$money = static fn($pence) => \TomFMC\Billing\Money::formatPence((int)$pence);
$accountOptions = [];
foreach ($data['customers'] as $customer) {
    $accountOptions[] = ['id' => $customer['account_id'], 'label' => $customer['display_name'] . ' — ' . $customer['account_type'] . ' — #' . $customer['account_id']];
}
?>
<?php if (!empty($data['invoiceDetail'])): $invoice = $data['invoiceDetail']; ?>
<style>@media print { .no-print { display:none !important; } body { background:#fff !important; } }</style>
<div class="container-fluid" style="max-width:900px">
    <div class="no-print" style="margin:15px 0"><button class="btn btn-primary" onclick="window.print()">Print invoice</button> <a class="btn btn-default" href="config.php?display=tomfreepbxmobilecredit">Back to billing</a></div>
    <h1>Invoice <?php echo $e($invoice['invoice_number']); ?></h1>
    <p><strong><?php echo $e($invoice['display_name']); ?></strong><br><?php echo nl2br($e($invoice['billing_address'])); ?><br><?php echo $e($invoice['email']); ?></p>
    <p>Issued: <?php echo $e($invoice['issued_at'] ?: 'Draft'); ?> · Due: <?php echo $e($invoice['due_at']); ?> · Status: <?php echo $e($invoice['status']); ?></p>
    <p>Service period: <?php echo $e($invoice['period_start']); ?> to <?php echo $e($invoice['period_end']); ?></p>
    <table class="table table-bordered"><thead><tr><th>Description</th><th>Qty</th><th>Unit price</th><th>Line total</th></tr></thead><tbody>
    <?php foreach ($invoice['lines'] as $line): ?><tr><td><?php echo $e($line['description']); ?></td><td><?php echo (int)$line['quantity']; ?></td><td><?php echo $money($line['unit_amount_pence']); ?></td><td><?php echo $money($line['line_total_pence']); ?></td></tr><?php endforeach; ?>
    </tbody></table>
    <table class="table" style="max-width:360px;margin-left:auto"><tr><th>Subtotal</th><td><?php echo $money($invoice['subtotal_pence']); ?></td></tr><tr><th>Tax (<?php echo $invoice['tax_rate_basis_points'] === null ? 'not set' : number_format(((int)$invoice['tax_rate_basis_points'])/100,2).'%'; ?>)</th><td><?php echo $invoice['tax_pence'] === null ? 'Not calculated' : $money($invoice['tax_pence']); ?></td></tr><tr><th>Total</th><td><strong><?php echo $money($invoice['total_pence']); ?></strong></td></tr></table>
    <?php if (!empty($invoice['payment_reference'])): ?><p>Payment reference: <?php echo $e($invoice['payment_reference']); ?></p><?php endif; ?>
</div>
<?php return; endif; ?>
<div class="container-fluid">
    <h1><?php echo $e(_('Tom FreePBX Mobile Credit')); ?></h1>
    <p class="text-muted"><?php echo $e(_('Manage customers, prepaid balances, manual payments, monthly plans, subscriptions, invoices and statements. Live call charging is not enabled.')); ?></p>
    <?php if ($flash): ?>
        <div class="alert alert-<?php echo $flash['type'] === 'success' ? 'success' : 'danger'; ?>" role="status"><?php echo $e($flash['message']); ?></div>
    <?php endif; ?>

    <ul class="nav nav-tabs" role="tablist">
        <li class="active"><a href="#customers" data-toggle="tab">Customers & accounts</a></li>
        <li><a href="#payments" data-toggle="tab">Manual payments</a></li>
        <li><a href="#plans" data-toggle="tab">Monthly packages</a></li>
        <li><a href="#subscriptions" data-toggle="tab">Subscriptions</a></li>
        <li><a href="#invoices" data-toggle="tab">Invoices</a></li>
        <li><a href="#statements" data-toggle="tab">Statements</a></li>
        <li><a href="#call-tariffs" data-toggle="tab">Call tariffs</a></li>
    </ul>

    <div class="tab-content" style="padding-top:20px">
        <section class="tab-pane active" id="customers">
            <div class="row">
                <div class="col-md-7">
                    <h3>Customer accounts</h3>
                    <div class="table-responsive"><table class="table table-striped">
                        <thead><tr><th>Customer</th><th>Account</th><th>Extensions</th><th>Balance</th><th>Monthly overage cap</th><th>Status</th></tr></thead><tbody>
                        <?php foreach ($data['customers'] as $customer): ?>
                            <tr>
                                <td><strong><?php echo $e($customer['display_name']); ?></strong><br><small><?php echo $e($customer['email']); ?></small></td>
                                <td>#<?php echo (int)$customer['account_id']; ?> · <?php echo $e(strtoupper($customer['account_type'])); ?></td>
                                <td><?php echo $e($customer['extensions'] ?: '—'); ?></td>
                                <td><?php echo $money($customer['balance_pence']); ?></td>
                                <td><?php echo $customer['account_type'] === 'contract' ? $money($customer['overage_limit_pence']) : '—'; ?></td>
                                <td><?php echo $e($customer['status']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$data['customers']): ?><tr><td colspan="6">No customers yet.</td></tr><?php endif; ?>
                        </tbody>
                    </table></div>
                </div>
                <div class="col-md-5">
                    <h3>Create customer</h3>
                    <form method="post">
                        <input type="hidden" name="_tomfmc_csrf" value="<?php echo $e($csrf); ?>"><input type="hidden" name="tomfmc_action" value="create_customer">
                        <div class="form-group"><label>Name / company contact</label><input class="form-control" name="display_name" maxlength="190" required></div>
                        <div class="form-group"><label>Company (optional)</label><input class="form-control" name="company_name" maxlength="190"></div>
                        <div class="form-group"><label>Email</label><input class="form-control" type="email" name="email"></div>
                        <div class="form-group"><label>Billing address</label><textarea class="form-control" name="billing_address" rows="2"></textarea></div>
                        <div class="form-group"><label>Billing account type</label><select class="form-control" name="account_type"><option value="payg">PAYG prepaid</option><option value="contract">Monthly contract</option></select></div>
                        <div class="form-group"><label>Extensions (comma or space separated)</label><input class="form-control" name="extensions" placeholder="201, 202"></div>
                        <button class="btn btn-primary" type="submit">Create customer</button>
                    </form>
                </div>
            </div>
            <hr>
            <div class="row">
                <div class="col-md-6">
                    <h3>Assign extension</h3>
                    <form method="post" class="form-inline">
                        <input type="hidden" name="_tomfmc_csrf" value="<?php echo $e($csrf); ?>"><input type="hidden" name="tomfmc_action" value="assign_extension">
                        <select class="form-control" name="account_id" required><?php foreach ($accountOptions as $o): ?><option value="<?php echo (int)$o['id']; ?>"><?php echo $e($o['label']); ?></option><?php endforeach; ?></select>
                        <input class="form-control" name="extension" placeholder="Extension" required>
                        <button class="btn btn-default" type="submit">Assign</button>
                    </form>
                </div>
                <div class="col-md-6">
                    <h3>Customer portal login</h3>
                    <p class="help-block">Create one login for this account. Use a temporary password of at least 12 characters and share it securely.</p>
                    <form method="post">
                        <input type="hidden" name="_tomfmc_csrf" value="<?php echo $e($csrf); ?>"><input type="hidden" name="tomfmc_action" value="create_portal_login">
                        <div class="form-group"><label>Account</label><select class="form-control" name="account_id" required><?php foreach ($accountOptions as $o): ?><option value="<?php echo (int)$o['id']; ?>"><?php echo $e($o['label']); ?></option><?php endforeach; ?></select></div>
                        <div class="form-group"><label>Customer email (must match billing contact)</label><input class="form-control" type="email" name="email" required></div>
                        <div class="form-group"><label>Temporary password (12+ characters)</label><input class="form-control" type="password" name="password" minlength="12" autocomplete="new-password" required></div>
                        <button class="btn btn-primary" type="submit">Create portal login</button>
                    </form>
                </div>
                <div class="col-md-6">
                    <h3>Contract overage spending cap</h3>
                    <p class="help-block">Set a hard monthly maximum for out-of-bundle call charges. £0.00 disables overage. The plan must also have an overage rate configured.</p>
                    <form method="post">
                        <input type="hidden" name="_tomfmc_csrf" value="<?php echo $e($csrf); ?>"><input type="hidden" name="tomfmc_action" value="set_overage_limit">
                        <div class="form-group"><label>Contract account</label><select class="form-control" name="account_id" required><?php foreach ($data['customers'] as $customer): if ($customer['account_type'] !== 'contract') continue; ?><option value="<?php echo (int)$customer['account_id']; ?>"><?php echo $e($customer['display_name'].' — #'.$customer['account_id']); ?></option><?php endforeach; ?></select></div>
                        <div class="form-group"><label>Monthly overage cap (£)</label><input class="form-control" name="overage_limit" placeholder="10.00" required></div>
                        <button class="btn btn-warning" type="submit">Save spending cap</button>
                    </form>
                </div>
                <div class="col-md-6">
                    <h3>Adjust PAYG balance</h3>
                    <form method="post">
                        <input type="hidden" name="_tomfmc_csrf" value="<?php echo $e($csrf); ?>"><input type="hidden" name="tomfmc_action" value="adjust_balance">
                        <div class="form-group"><label>Account</label><select class="form-control" name="account_id" required><?php foreach ($accountOptions as $o): ?><option value="<?php echo (int)$o['id']; ?>"><?php echo $e($o['label']); ?></option><?php endforeach; ?></select></div>
                        <div class="form-group"><label>Adjustment (£, use a minus sign to debit)</label><input class="form-control" name="amount" placeholder="10.00 or -2.50" required></div>
                        <div class="form-group"><label>Reason (mandatory audit note)</label><input class="form-control" name="reason" maxlength="255" required></div>
                        <button class="btn btn-warning" type="submit">Adjust balance</button>
                    </form>
                </div>
            </div>
        </section>

        <section class="tab-pane" id="payments">
            <div class="row">
                <div class="col-md-5">
                    <h3>Record manual payment</h3>
                    <form method="post">
                        <input type="hidden" name="_tomfmc_csrf" value="<?php echo $e($csrf); ?>"><input type="hidden" name="tomfmc_action" value="submit_manual_payment">
                        <div class="form-group"><label>Customer account</label><select class="form-control" name="account_id" required><?php foreach ($accountOptions as $o): ?><option value="<?php echo (int)$o['id']; ?>"><?php echo $e($o['label']); ?></option><?php endforeach; ?></select></div>
                        <div class="form-group"><label>Amount (£)</label><input class="form-control" name="amount" placeholder="20.00" required></div>
                        <div class="form-group"><label>Payment reference</label><input class="form-control" name="reference" maxlength="190"></div>
                        <div class="form-group"><label>Notes</label><textarea class="form-control" name="notes"></textarea></div>
                        <button class="btn btn-primary" type="submit">Submit for approval</button>
                    </form>
                    <p class="help-block">Pending payments do not increase the balance until an administrator approves them.</p>
                    <hr>
                    <h3>Issue telephone top-up PIN</h3>
                    <p class="help-block">Only issue after payment is confirmed. The 12-digit PIN is shown once; give it to the customer securely.</p>
                    <form method="post">
                        <input type="hidden" name="_tomfmc_csrf" value="<?php echo $e($csrf); ?>"><input type="hidden" name="tomfmc_action" value="issue_topup_voucher">
                        <div class="form-group"><label>PAYG account</label><select class="form-control" name="account_id" required><?php foreach ($data['customers'] as $customer): if ($customer['account_type'] !== 'payg') continue; ?><option value="<?php echo (int)$customer['account_id']; ?>"><?php echo $e($customer['display_name'].' — #'.$customer['account_id']); ?></option><?php endforeach; ?></select></div>
                        <div class="form-group"><label>Voucher value (£1.00–£500.00)</label><input class="form-control" name="voucher_amount" placeholder="10.00" required></div>
                        <button class="btn btn-primary" type="submit">Generate one-time PIN</button>
                    </form>

                </div>
                <div class="col-md-7">
                    <h3>Awaiting approval</h3>
                    <div class="table-responsive"><table class="table table-striped">
                        <thead><tr><th>Customer</th><th>Amount</th><th>Reference</th><th>Action</th></tr></thead><tbody>
                        <?php foreach ($data['payments'] as $payment): ?>
                            <tr><td><?php echo $e($payment['display_name']); ?></td><td><?php echo $money($payment['amount_pence']); ?></td><td><?php echo $e($payment['external_reference']); ?></td>
                            <td>
                                <form method="post" style="display:inline">
                                    <input type="hidden" name="_tomfmc_csrf" value="<?php echo $e($csrf); ?>"><input type="hidden" name="tomfmc_action" value="approve_payment"><input type="hidden" name="payment_id" value="<?php echo (int)$payment['id']; ?>">
                                    <button class="btn btn-success btn-xs" type="submit">Approve</button>
                                </form>
                                <form method="post" style="margin-top:5px">
                                    <input type="hidden" name="_tomfmc_csrf" value="<?php echo $e($csrf); ?>"><input type="hidden" name="tomfmc_action" value="reject_payment"><input type="hidden" name="payment_id" value="<?php echo (int)$payment['id']; ?>">
                                    <input class="form-control input-sm" name="reason" placeholder="Rejection reason" required>
                                    <button class="btn btn-danger btn-xs" type="submit">Reject</button>
                                </form>
                            </td></tr>
                        <?php endforeach; ?>
                        <?php if (!$data['payments']): ?><tr><td colspan="4">No payments awaiting approval.</td></tr><?php endif; ?>
                        </tbody>
                    </table></div>
                </div>
            </div>
        </section>

        <section class="tab-pane" id="plans">
            <div class="row">
                <div class="col-md-5">
                    <h3>Create monthly package</h3>
                    <form method="post">
                        <input type="hidden" name="_tomfmc_csrf" value="<?php echo $e($csrf); ?>"><input type="hidden" name="tomfmc_action" value="create_plan">
                        <div class="form-group"><label>Plan code</label><input class="form-control" name="plan_code" placeholder="uk-basic" required></div>
                        <div class="form-group"><label>Plan name</label><input class="form-control" name="plan_name" required></div>
                        <div class="form-group"><label>Package type</label><select class="form-control" name="plan_type"><option value="minute_bundle">Fixed minute bundle</option><option value="unlimited">Unlimited (selected destinations only)</option></select></div>
                        <div class="form-group"><label>Monthly price (£)</label><input class="form-control" name="price" placeholder="19.99" required></div>
                        <div class="form-group"><label>Included minutes (minute bundle only)</label><input class="form-control" type="number" min="1" name="included_minutes"></div>
                        <div class="form-group"><label>Included destination classes (comma separated)</label><input class="form-control" name="included_destinations" placeholder="uk_landline,uk_mobile" required></div>
                        <div class="form-group"><label>Overage rate (£ per minute, optional)</label><input class="form-control" name="overage_rate" placeholder="0.05"></div>
                        <div class="form-group"><label>Billing increment (seconds)</label><input class="form-control" type="number" min="1" max="3600" name="billing_increment_seconds" value="60"></div>
                        <div class="form-group"><label>Connection fee (£)</label><input class="form-control" name="connection_fee" value="0.00"></div>
                        <button class="btn btn-primary" type="submit">Save draft package</button>
                    </form>
                </div>
                <div class="col-md-7">
                    <h3>Available packages</h3>
                    <table class="table table-striped"><thead><tr><th>Plan</th><th>Type</th><th>Price</th><th>Status</th><th></th></tr></thead><tbody>
                    <?php foreach ($data['plans'] as $plan): ?>
                        <tr><td><?php echo $e($plan['plan_name']); ?><br><small><?php echo $e($plan['plan_code']); ?> v<?php echo (int)$plan['version']; ?></small></td>
                        <td><?php echo $e($plan['plan_type']); ?></td><td><?php echo $money($plan['price_pence']); ?>/month</td><td><?php echo $e($plan['status']); ?></td><td>
                        <?php if ($plan['status'] === 'draft'): ?><form method="post"><input type="hidden" name="_tomfmc_csrf" value="<?php echo $e($csrf); ?>"><input type="hidden" name="tomfmc_action" value="activate_plan"><input type="hidden" name="plan_id" value="<?php echo (int)$plan['id']; ?>"><button class="btn btn-success btn-xs">Activate</button></form><?php endif; ?>
                        </td></tr>
                    <?php endforeach; ?>
                    <?php if (!$data['plans']): ?><tr><td colspan="5">No packages created.</td></tr><?php endif; ?>
                    </tbody></table>
                </div>
            </div>
        </section>

        <section class="tab-pane" id="subscriptions">
            <div class="row">
                <div class="col-md-5">
                    <h3>Create subscription</h3>
                    <form method="post">
                        <input type="hidden" name="_tomfmc_csrf" value="<?php echo $e($csrf); ?>"><input type="hidden" name="tomfmc_action" value="create_subscription">
                        <div class="form-group"><label>Contract account</label><select class="form-control" name="account_id" required><?php foreach ($data['customers'] as $customer): if ($customer['account_type'] === 'contract'): ?><option value="<?php echo (int)$customer['account_id']; ?>"><?php echo $e($customer['display_name']); ?> (#<?php echo (int)$customer['account_id']; ?>)</option><?php endif; endforeach; ?></select></div>
                        <div class="form-group"><label>Active plan</label><select class="form-control" name="plan_id" required><?php foreach ($data['plans'] as $plan): if ($plan['status'] === 'active'): ?><option value="<?php echo (int)$plan['id']; ?>"><?php echo $e($plan['plan_name']); ?> — <?php echo $money($plan['price_pence']); ?></option><?php endif; endforeach; ?></select></div>
                        <div class="form-group"><label>Contract start date</label><input class="form-control" type="date" name="start_date" required></div>
                        <button class="btn btn-primary" type="submit">Create subscription</button>
                    </form>
                </div>
                <div class="col-md-7">
                    <h3>Subscriptions & renewals</h3>
                    <table class="table table-striped"><thead><tr><th>Customer</th><th>Package</th><th>Period</th><th>Next renewal</th><th>Status / actions</th></tr></thead><tbody>
                    <?php foreach ($data['subscriptions'] as $sub): ?>
                        <tr><td><?php echo $e($sub['display_name']); ?></td><td><?php echo $e($sub['plan_name']); ?><br><?php echo $money($sub['price_pence']); ?></td>
                        <td><?php echo $e($sub['period_start']); ?> to <?php echo $e($sub['period_end']); ?></td><td><?php echo $e($sub['next_billing_date']); ?></td>
                        <td><?php echo $e($sub['status']); ?>
                            <?php if ($sub['status'] === 'active'): ?><form method="post" style="display:inline"><input type="hidden" name="_tomfmc_csrf" value="<?php echo $e($csrf); ?>"><input type="hidden" name="tomfmc_action" value="renew_subscription"><input type="hidden" name="subscription_id" value="<?php echo (int)$sub['id']; ?>"><button class="btn btn-default btn-xs">Prepare renewal</button></form><?php endif; ?>
                            <?php if (in_array($sub['status'], ['active','pending_payment'], true)): ?><form method="post" style="display:inline"><input type="hidden" name="_tomfmc_csrf" value="<?php echo $e($csrf); ?>"><input type="hidden" name="tomfmc_action" value="cancel_subscription"><input type="hidden" name="subscription_id" value="<?php echo (int)$sub['id']; ?>"><button class="btn btn-danger btn-xs">Cancel</button></form><?php endif; ?>
                        </td></tr>
                    <?php endforeach; ?>
                    <?php if (!$data['subscriptions']): ?><tr><td colspan="5">No subscriptions yet.</td></tr><?php endif; ?>
                    </tbody></table>
                </div>
            </div>
            <hr>
            <h3>Create completed-period overage invoice</h3>
            <p class="help-block">Creates a draft invoice from settled rated overage calls. The period must be complete and no overage calls may remain unsettled. Review and issue it using the normal tax workflow.</p>
            <form method="post" class="form-inline">
                <input type="hidden" name="_tomfmc_csrf" value="<?php echo $e($csrf); ?>"><input type="hidden" name="tomfmc_action" value="create_overage_invoice">
                <select class="form-control" name="subscription_id" required><?php foreach ($data['subscriptions'] as $sub): ?><option value="<?php echo (int)$sub['id']; ?>"><?php echo $e($sub['display_name'].' — '.$sub['plan_name'].' (#'.$sub['id'].')'); ?></option><?php endforeach; ?></select>
                <input class="form-control" type="date" name="period_start" required>
                <input class="form-control" type="date" name="period_end" required>
                <button class="btn btn-primary" type="submit">Generate overage invoice</button>
            </form>
        </section>

        <section class="tab-pane" id="invoices">
            <h3>Invoices</h3>
            <p class="help-block">New subscription invoices are created as drafts. Enter the correct applicable tax rate before issuing; obtain accounting advice for your VAT position.</p>
            <div class="table-responsive"><table class="table table-striped">
                <thead><tr><th>Invoice</th><th>Type</th><th>Customer</th><th>Period</th><th>Total</th><th>Status / actions</th></tr></thead><tbody>
                <?php foreach ($data['invoices'] as $invoice): ?>
                    <tr><td><?php echo $e($invoice['invoice_number']); ?></td><td><?php echo $e($invoice['invoice_type'] ?? 'subscription'); ?></td><td><?php echo $e($invoice['display_name']); ?></td>
                    <td><?php echo $e($invoice['period_start']); ?> to <?php echo $e($invoice['period_end']); ?></td>
                    <td><?php echo $money($invoice['total_pence']); ?></td><td><?php echo $e($invoice['status']); ?>
                    <?php if ($invoice['status'] === 'draft'): ?><form method="post" class="form-inline"><input type="hidden" name="_tomfmc_csrf" value="<?php echo $e($csrf); ?>"><input type="hidden" name="tomfmc_action" value="issue_invoice"><input type="hidden" name="invoice_id" value="<?php echo (int)$invoice['id']; ?>"><input class="form-control input-sm" name="tax_rate" placeholder="Tax %" value="" required style="width:75px"><button class="btn btn-primary btn-xs">Issue</button></form><?php endif; ?>
                    <?php if (in_array($invoice['status'], ['issued','overdue'], true)): ?><form method="post" class="form-inline"><input type="hidden" name="_tomfmc_csrf" value="<?php echo $e($csrf); ?>"><input type="hidden" name="tomfmc_action" value="mark_invoice_paid"><input type="hidden" name="invoice_id" value="<?php echo (int)$invoice['id']; ?>"><input class="form-control input-sm" name="reference" placeholder="Bank/cash reference" required><button class="btn btn-success btn-xs">Mark paid</button></form><?php endif; ?>
                    </td></tr>
                <?php endforeach; ?>
                <?php if (!$data['invoices']): ?><tr><td colspan="6">No invoices generated.</td></tr><?php endif; ?>
                </tbody>
            </table></div>
        </section>

        <section class="tab-pane" id="statements">
            <h3>Customer account statement</h3>
            <form method="get" class="form-inline">
                <input type="hidden" name="display" value="tomfreepbxmobilecredit">
                <select class="form-control" name="statement_account" required><?php foreach ($accountOptions as $o): ?><option value="<?php echo (int)$o['id']; ?>" <?php echo (isset($_GET['statement_account']) && (int)$_GET['statement_account'] === (int)$o['id'] ? 'selected' : ''); ?>><?php echo $e($o['label']); ?></option><?php endforeach; ?></select>
                <input class="form-control" type="date" name="from" value="<?php echo $e($_GET['from'] ?? gmdate('Y-m-01')); ?>" required>
                <input class="form-control" type="date" name="to" value="<?php echo $e($_GET['to'] ?? gmdate('Y-m-d')); ?>" required>
                <button class="btn btn-default" type="submit">View statement</button>
            </form>
            <div class="table-responsive" style="margin-top:15px"><table class="table table-striped">
                <thead><tr><th>Date</th><th>Type</th><th>Description</th><th>Amount</th><th>Balance after</th></tr></thead><tbody>
                <?php foreach ($statement as $entry): ?>
                    <tr><td><?php echo $e($entry['entry_date']); ?></td><td><?php echo $e($entry['entry_type']); ?></td><td><?php echo $e($entry['description']); ?></td><td><?php echo $money($entry['amount_pence']); ?></td><td><?php echo $entry['balance_after_pence'] === null ? '—' : $money($entry['balance_after_pence']); ?></td></tr>
                <?php endforeach; ?>
                <?php if (!$statement): ?><tr><td colspan="5">Choose an account and date range to view its ledger statement.</td></tr><?php endif; ?>
                </tbody></table></div>
        </section>
        <section class="tab-pane" id="call-tariffs">
            <div class="row">
                <div class="col-md-5">
                    <h3>Destination tariff</h3>
                    <p class="help-block">Rates use longest matching dial prefix. Schedule each version by date; previous rates are retained for history and active calls keep their saved rate.</p>
                    <form method="post">
                        <input type="hidden" name="_tomfmc_csrf" value="<?php echo $e($csrf); ?>"><input type="hidden" name="tomfmc_action" value="save_rate">
                        <div class="form-group"><label>Dial prefix</label><input class="form-control" name="prefix" maxlength="16" placeholder="44" required></div>
                        <div class="form-group"><label>Destination class</label><input class="form-control" name="destination_class" maxlength="40" placeholder="uk_mobile" required></div>
                        <div class="form-group"><label>Rate (£ per minute)</label><input class="form-control" name="rate_per_minute" placeholder="0.08" required></div>
                        <div class="form-group"><label>Connection fee (£)</label><input class="form-control" name="connection_fee" value="0.00" required></div>
                        <div class="form-group"><label>Billing increment (seconds)</label><input class="form-control" type="number" min="1" max="3600" name="billing_increment_seconds" value="60" required></div>
                        <div class="form-group"><label>Effective from</label><input class="form-control" type="date" name="effective_from" value="<?php echo $e(gmdate('Y-m-d')); ?>" required></div>
                        <div class="form-group"><label>Effective until (optional)</label><input class="form-control" type="date" name="effective_until"></div>
                        <button class="btn btn-primary" type="submit">Schedule tariff version</button>
                    </form>
                </div>
                <div class="col-md-7">
                    <h3>Configured tariffs</h3>
                    <table class="table table-striped"><thead><tr><th>Prefix</th><th>Class</th><th>Rate/min</th><th>Connection</th><th>Increment</th><th>Effective period</th><th>Status</th></tr></thead><tbody>
                    <?php foreach (($data['rates'] ?? []) as $rate): ?><tr><td><?php echo $e($rate['prefix']); ?></td><td><?php echo $e($rate['destination_class']); ?></td><td><?php echo $money($rate['rate_pence_per_minute']); ?></td><td><?php echo $money($rate['connection_fee_pence']); ?></td><td><?php echo (int)$rate['billing_increment_seconds']; ?> sec</td><td><?php echo $e($rate['effective_from']); ?> to <?php echo $e($rate['effective_until'] ?: 'open'); ?></td><td><?php echo $e($rate['status']); ?></td></tr><?php endforeach; ?>
                    <?php if (empty($data['rates'])): ?><tr><td colspan="7">No tariffs configured.</td></tr><?php endif; ?>
                    </tbody></table>
                </div>
            </div>
            <div class="alert alert-warning">Live call authorisation is not automatically enabled. Test outbound routing, maximum call duration, settlement and emergency-call handling on a staging PBX first.</div>
        </section>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var params = new URLSearchParams(window.location.search);
    if (params.has('statement_account')) {
        var tab = document.querySelector('a[href="#statements"]');
        if (tab) tab.click();
    }
});
</script>
