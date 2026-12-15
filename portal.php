<?php
declare(strict_types=1);

/**
 * Standalone customer portal entry point.
 * Publish only behind HTTPS; session cookies are Secure/HttpOnly/SameSite=Strict.
 */
if (PHP_SAPI === 'cli') { http_response_code(404); exit; }
if (session_status() !== PHP_SESSION_ACTIVE) {
    ini_set('session.use_strict_mode','1');
    ini_set('session.cookie_httponly','1');
    ini_set('session.cookie_secure','1');
    ini_set('session.cookie_samesite','Strict');
    session_name('tomfmc_customer');
    session_start();
}
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
require_once __DIR__ . '/lib/bootstrap.php';
$freepbx = \FreePBX::create();
$db = $freepbx->Database;
$portal = new \TomFMC\Billing\CustomerPortalService($db);
$documents = new \TomFMC\Billing\CustomerDocumentService($db);
$sumup = new \TomFMC\Billing\SumUpCheckoutService($db);
$paypal = new \TomFMC\Billing\PayPalCheckoutService($db);
$escape = static fn($v) => htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');
$csrf = $_SESSION['_csrf'] ??= bin2hex(random_bytes(32));
$token = (string)($_SESSION['_portal_token'] ?? '');
$user = $token !== '' ? $portal->sessionUser($token) : null;
$error = '';
$success = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action=(string)($_POST['action'] ?? '');
    if (!hash_equals((string)$csrf,(string)($_POST['_csrf'] ?? ''))) {
        if (in_array($action, ['sumup_wallet_create','sumup_wallet_confirm'], true)) {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code(403);
            echo json_encode(['ok'=>false,'message'=>'Security token expired. Refresh the page and try again.']);
            exit;
        }
        http_response_code(403); exit('Security token expired. Refresh and try again.');
    }
    if (!$user && in_array($action, ['sumup_wallet_create','sumup_wallet_confirm'], true)) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(401);
        echo json_encode(['ok'=>false,'message'=>'Please sign in again.']);
        exit;
    }
    try {
        if ($action === 'login') {
            $identity=$portal->authenticate((string)($_POST['email'] ?? ''),(string)($_POST['password'] ?? ''),(string)($_SERVER['REMOTE_ADDR'] ?? ''));
            if (!$identity) throw new \DomainException('Login failed. Check your details or try again later.');
            session_regenerate_id(true);
            $token=$portal->createSession((int)$identity['id'],(string)($_SERVER['REMOTE_ADDR'] ?? ''),(string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
            $_SESSION['_portal_token']=$token;
            header('Location: portal.php'); exit;
        }
        if ($action === 'logout') {
            if ($token !== '') $portal->revokeSession($token);
            unset($_SESSION['_portal_token']);
            session_regenerate_id(true);
            header('Location: portal.php'); exit;
        }
        if (!$user) throw new \DomainException('Please sign in again.');
        if ($action === 'sumup_wallet_create') {
            header('Content-Type: application/json; charset=utf-8');
            try {
                if (!$user) throw new \DomainException('Please sign in again.');
                $amount=\TomFMC\Billing\Money::poundsToPence((string)($_POST['wallet_amount'] ?? '0'));
                $baseUrl=trim((string)getenv('TOMFMC_PORTAL_BASE_URL'));
                $walletOrder=$sumup->createWalletCheckoutForCustomer((int)$user['id'],$amount,$baseUrl);
                echo json_encode(['ok'=>true]+$walletOrder, JSON_THROW_ON_ERROR);
            } catch (\Throwable $walletError) {
                http_response_code(400);
                echo json_encode(['ok'=>false,'message'=>$walletError->getMessage()]);
            }
            exit;
        }
        if ($action === 'sumup_wallet_confirm') {
            header('Content-Type: application/json; charset=utf-8');
            try {
                if (!$user) throw new \DomainException('Please sign in again.');
                $checkoutId=(string)($_POST['checkout_id'] ?? '');
                if (!$sumup->verifyAndFulfilForCustomer((int)$user['id'],$checkoutId)) {
                    throw new \DomainException('SumUp has not confirmed this wallet payment. Your account has not been credited yet.');
                }
                echo json_encode(['ok'=>true]);
            } catch (\Throwable $walletError) {
                http_response_code(400);
                echo json_encode(['ok'=>false,'message'=>$walletError->getMessage()]);
            }
            exit;
        }
        if ($action === 'sumup_checkout') {
            $amount=\TomFMC\Billing\Money::poundsToPence((string)($_POST['sumup_amount'] ?? '0'));
            $baseUrl=trim((string)getenv('TOMFMC_PORTAL_BASE_URL'));
            if ($baseUrl === '') throw new \RuntimeException('Online checkout is not configured. Please contact the billing team.');
            $checkoutUrl=$sumup->createForCustomer((int)$user['id'],$amount,$baseUrl);
            header('Location: '.$checkoutUrl, true, 303); exit;
        }
        if ($action === 'paypal_checkout') {
            $amount=\TomFMC\Billing\Money::poundsToPence((string)($_POST['paypal_amount'] ?? '0'));
            $baseUrl=trim((string)getenv('TOMFMC_PORTAL_BASE_URL'));
            if ($baseUrl === '') throw new \RuntimeException('Online checkout is not configured. Please contact the billing team.');
            $approvalUrl=$paypal->createForCustomer((int)$user['id'],$amount,$baseUrl);
            header('Location: '.$approvalUrl, true, 303); exit;
        }
        if ($action === 'reveal_paypal_pin') {
            $pinData=$paypal->customerPin((int)$user['id'],(int)($_POST['paypal_order_row_id'] ?? 0));
            if (!$pinData) throw new \DomainException('That voucher is not available.');
            $_SESSION['_revealed_paypal_pin']=['order_id'=>(int)$pinData['id'],'pin'=>(string)$pinData['pin']];
            header('Location: portal.php', true, 303); exit;
        }
        if ($action === 'reveal_sumup_pin') {
            $pinData=$sumup->customerPin((int)$user['id'],(int)($_POST['order_id'] ?? 0));
            if (!$pinData) throw new \DomainException('That voucher is not available.');
            $_SESSION['_revealed_sumup_pin']=['order_id'=>(int)$pinData['id'],'pin'=>(string)$pinData['pin']];
            header('Location: portal.php', true, 303); exit;
        }
        if ($action === 'topup') {
            $amount=\TomFMC\Billing\Money::poundsToPence((string)($_POST['amount'] ?? '0'));
            $portal->submitTopupRequest((int)$user['id'],$amount,(string)($_POST['reference'] ?? ''),(string)($_POST['notes'] ?? ''));
            $success='Your top-up request has been submitted for administrator approval. Your balance has not yet changed.';
        }
    } catch (\Throwable $ex) { $error=$ex->getMessage(); }
}
if ($user && isset($_GET['paypal_return'])) {
    try {
        $paypalOrderId=(string)($_GET['token'] ?? '');
        if (!$paypal->captureForCustomer((int)$user['id'],$paypalOrderId)) {
            throw new \DomainException('PayPal has not confirmed this payment. Your account has not been credited.');
        }
        $_SESSION['_paypal_flash']='PayPal payment confirmed. Your voucher is ready below.';
    } catch (\Throwable $ex) {
        $_SESSION['_paypal_flash_error']='PayPal payment could not yet be confirmed. If you were charged, contact the billing team with your PayPal transaction details.';
    }
    header('Location: portal.php', true, 303); exit;
}
if ($user && isset($_GET['paypal_cancel'])) {
    $_SESSION['_paypal_flash']='PayPal checkout was cancelled. No voucher was issued.';
    header('Location: portal.php', true, 303); exit;
}
if (isset($_SESSION['_paypal_flash'])) { $success=(string)$_SESSION['_paypal_flash']; unset($_SESSION['_paypal_flash']); }
if (isset($_SESSION['_paypal_flash_error'])) { $error=(string)$_SESSION['_paypal_flash_error']; unset($_SESSION['_paypal_flash_error']); }

if (!$user && $token !== '') { $portal->revokeSession($token); unset($_SESSION['_portal_token']); }

if ($user && isset($_GET['invoice_pdf'])) {
    try {
        $pdf=$documents->invoicePdf((int)$user['id'],(int)$_GET['invoice_pdf']);
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="invoice-'.(int)$_GET['invoice_pdf'].'.pdf"');
        header('Content-Length: '.strlen($pdf));
        echo $pdf; exit;
    } catch (\Throwable $ex) { http_response_code(404); exit('Invoice unavailable.'); }
}
if ($user && isset($_GET['statement_pdf'])) {
    $from=(string)($_GET['from'] ?? gmdate('Y-m-01'));
    $to=(string)($_GET['to'] ?? gmdate('Y-m-d'));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/',$from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/',$to) || $from>$to) {
        http_response_code(400); exit('Invalid statement period.');
    }
    try {
        $pdf=$documents->statementPdf((int)$user['id'],$from,$to);
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="statement-'.$from.'-'.$to.'.pdf"');
        header('Content-Length: '.strlen($pdf));
        echo $pdf; exit;
    } catch (\Throwable $ex) { http_response_code(400); exit('Statement unavailable.'); }
}
$data=$user ? $portal->dashboard((int)$user['id']) : null;
$sumupOrders=[];
$revealedSumupPin=null;
$paypalOrders=[];
$revealedPaypalPin=null;
if ($user) {
    $ordersQ=$db->prepare("SELECT id,amount_pence,status,created_at,paid_at FROM tomfmc_sumup_orders WHERE account_id=:account ORDER BY id DESC LIMIT 20");
    $ordersQ->execute([':account'=>(int)$data['account']['id']]);
    $sumupOrders=$ordersQ->fetchAll(\PDO::FETCH_ASSOC);
    $flash=$_SESSION['_revealed_sumup_pin'] ?? null;
    if (is_array($flash)) {
        foreach ($sumupOrders as $order) {
            if ((int)$order['id']===(int)($flash['order_id'] ?? 0) && $order['status']==='paid') {
                $revealedSumupPin=(string)($flash['pin'] ?? '');
                break;
            }
        }
    }
    $paypalQ=$db->prepare("SELECT id,amount_pence,status,created_at,paid_at FROM tomfmc_paypal_orders WHERE account_id=:account ORDER BY id DESC LIMIT 20");
    $paypalQ->execute([':account'=>(int)$data['account']['id']]);
    $paypalOrders=$paypalQ->fetchAll(\PDO::FETCH_ASSOC);
    $paypalFlash=$_SESSION['_revealed_paypal_pin'] ?? null;
    if (is_array($paypalFlash)) {
        foreach ($paypalOrders as $order) {
            if ((int)$order['id']===(int)($paypalFlash['order_id'] ?? 0) && $order['status']==='paid') {
                $revealedPaypalPin=(string)($paypalFlash['pin'] ?? '');
                break;
            }
        }
    }
}
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Customer account · Tom FreePBX Mobile Credit</title>
<style>
body{font:16px system-ui,sans-serif;background:#f4f6fa;color:#202938;margin:0}.wrap{max-width:1050px;margin:35px auto;padding:0 18px}.panel{background:white;border:1px solid #dfe4ec;border-radius:12px;padding:22px;margin:16px 0;box-shadow:0 2px 10px #16233a0a}input,button{font:inherit;padding:10px;border:1px solid #bac4d2;border-radius:6px;margin:5px 0}button{background:#174ea6;color:white;cursor:pointer;border:0}table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:10px;border-bottom:1px solid #e5e9ef}small,.muted{color:#5e6878}.error{color:#9b1c1c}.success{color:#12643a}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px}.balance{font-size:30px;font-weight:700}a{color:#174ea6}
</style></head><body><main class="wrap">
<h1>Tom FreePBX Mobile Credit</h1>
<?php if($error): ?><p class="error"><?php echo $escape($error); ?></p><?php endif; ?>
<?php if($success): ?><p class="success"><?php echo $escape($success); ?></p><?php endif; ?>
<?php if(!$user): ?>
<section class="panel" style="max-width:420px;margin:60px auto"><h2>Customer sign in</h2>
<form method="post"><input type="hidden" name="_csrf" value="<?php echo $escape($csrf); ?>">
<p><label>Email<br><input type="email" name="email" autocomplete="username" required style="width:95%"></label></p>
<p><label>Password<br><input type="password" name="password" autocomplete="current-password" required style="width:95%"></label></p>
<button name="action" value="login">Sign in</button></form>
<p class="muted">Contact your service provider if you need portal access.</p></section>
<?php else: ?>
<section class="panel"><form method="post" style="float:right"><input type="hidden" name="_csrf" value="<?php echo $escape($csrf); ?>"><button name="action" value="logout">Sign out</button></form>
<h2>Hello, <?php echo $escape($data['account']['display_name']); ?></h2><p class="muted">Account #<?php echo (int)$data['account']['id']; ?> · <?php echo $escape(strtoupper($data['account']['account_type'])); ?></p>
<div class="grid"><div><small>Current balance</small><div class="balance"><?php echo $escape(\TomFMC\Billing\Money::formatPence((int)$data['account']['balance_pence'])); ?></div></div><div><small>Account status</small><div class="balance" style="font-size:22px"><?php echo $escape($data['account']['status']); ?></div></div></div></section>
<?php if($data['account']['account_type']==='payg'): ?>
<section class="panel"><h2>Buy telephone credit online</h2><p class="muted">Choose SumUp Hosted Checkout for card payments, or use Apple Pay / Google Pay when your device, browser and merchant account support them. Your voucher PIN is issued only after SumUp confirms payment.</p>
<form method="post"><input type="hidden" name="_csrf" value="<?php echo $escape($csrf); ?>">
<label>Top-up amount (£)<br><input name="sumup_amount" type="number" min="1" max="500" step="0.01" value="10.00" required></label><br>
<button name="action" value="sumup_checkout">Continue to SumUp checkout</button></form>
<div id="sumup-wallet-area" data-public-key="<?php echo $escape((string)getenv('TOMFMC_SUMUP_PUBLIC_KEY')); ?>" data-csrf="<?php echo $escape($csrf); ?>" style="margin-top:1.25rem">
<h3>Express wallet checkout</h3>
<label>Top-up amount (£)<br><input id="sumup-wallet-amount" type="number" min="1" max="500" step="0.01" value="10.00" required></label>
<div id="sumup-wallet-buttons" style="margin-top:.75rem"></div>
<p id="sumup-wallet-message" class="muted" role="status" aria-live="polite">Apple Pay and Google Pay buttons appear when supported by this browser and merchant account.</p>
</div></section>
<?php if($revealedSumupPin !== null): ?><section class="panel"><h2>Your top-up voucher PIN</h2><p>Keep this 12-digit PIN safe. You can redeem it using the telephone top-up IVR.</p><p class="balance" style="letter-spacing:.12em"><?php echo $escape($revealedSumupPin); ?></p></section><?php endif; ?>
<section class="panel"><h2>Pay with PayPal</h2><p class="muted">PayPal Checkout is available alongside SumUp. Your voucher PIN is issued only after the payment has been captured and verified by the server.</p>
<form method="post"><input type="hidden" name="_csrf" value="<?php echo $escape($csrf); ?>">
<label>Top-up amount (£)<br><input name="paypal_amount" type="number" min="1" max="500" step="0.01" value="10.00" required></label><br>
<button name="action" value="paypal_checkout">Continue to PayPal</button></form></section>
<?php if($revealedPaypalPin !== null): ?><section class="panel"><h2>Your PayPal top-up voucher PIN</h2><p>Keep this 12-digit PIN safe. You can redeem it using the telephone top-up IVR.</p><p class="balance" style="letter-spacing:.12em"><?php echo $escape($revealedPaypalPin); ?></p></section><?php endif; ?>
<section class="panel"><h2>PayPal purchases</h2><table><thead><tr><th>Date</th><th>Amount</th><th>Status</th><th>Voucher</th></tr></thead><tbody>
<?php foreach($paypalOrders as $order): ?><tr><td><?php echo $escape($order['created_at']); ?></td><td><?php echo $escape(\TomFMC\Billing\Money::formatPence((int)$order['amount_pence'])); ?></td><td><?php echo $escape($order['status']); ?></td><td><?php if($order['status']==='paid'): ?><form method="post"><input type="hidden" name="_csrf" value="<?php echo $escape($csrf); ?>"><input type="hidden" name="paypal_order_row_id" value="<?php echo (int)$order['id']; ?>"><button name="action" value="reveal_paypal_pin">View PIN</button></form><?php else: ?>—<?php endif; ?></td></tr><?php endforeach; ?>
<?php if(!$paypalOrders): ?><tr><td colspan="4">No PayPal purchases yet.</td></tr><?php endif; ?></tbody></table></section>
<section class="panel"><h2>Online top-up purchases</h2><table><thead><tr><th>Date</th><th>Amount</th><th>Status</th><th>Voucher</th></tr></thead><tbody>
<?php foreach($sumupOrders as $order): ?><tr><td><?php echo $escape($order['created_at']); ?></td><td><?php echo $escape(\TomFMC\Billing\Money::formatPence((int)$order['amount_pence'])); ?></td><td><?php echo $escape($order['status']); ?></td><td><?php if($order['status']==='paid'): ?><form method="post"><input type="hidden" name="_csrf" value="<?php echo $escape($csrf); ?>"><input type="hidden" name="order_id" value="<?php echo (int)$order['id']; ?>"><button name="action" value="reveal_sumup_pin">View PIN</button></form><?php else: ?>—<?php endif; ?></td></tr><?php endforeach; ?>
<?php if(!$sumupOrders): ?><tr><td colspan="4">No online purchases yet.</td></tr><?php endif; ?></tbody></table></section>
<section class="panel"><h2>Request a manual top-up</h2><p class="muted">Requests are checked by the billing team. Credit is added only after approval and confirmation of payment.</p>
<form method="post"><input type="hidden" name="_csrf" value="<?php echo $escape($csrf); ?>">
<label>Amount (£)<br><input name="amount" inputmode="decimal" placeholder="10.00" required></label><br>
<label>Payment reference (optional)<br><input name="reference" maxlength="190"></label><br>
<label>Notes (optional)<br><input name="notes" maxlength="1000" style="width:95%"></label><br>
<button name="action" value="topup">Submit top-up request</button></form></section><?php endif; ?>
<section class="panel"><h2>Call history</h2><div style="overflow:auto"><table><thead><tr><th>Date</th><th>From</th><th>Destination</th><th>Duration</th><th>Charge</th></tr></thead><tbody>
<?php foreach($data['calls'] as $call): ?><tr><td><?php echo $escape($call['started_at']); ?></td><td><?php echo $escape($call['source_extension']); ?></td><td><?php echo $escape($call['destination']); ?></td><td><?php echo (int)$call['answered_seconds']; ?> sec</td><td><?php echo $escape(\TomFMC\Billing\Money::formatPence((int)$call['charge_pence'])); ?></td></tr><?php endforeach; ?>
<?php if(!$data['calls']): ?><tr><td colspan="5">No rated calls are available yet.</td></tr><?php endif; ?></tbody></table></div></section>
<section class="panel"><h2>Invoices</h2><table><thead><tr><th>Invoice</th><th>Period</th><th>Total</th><th>Status</th><th>Document</th></tr></thead><tbody>
<?php foreach($data['invoices'] as $invoice): ?><tr><td><?php echo $escape($invoice['invoice_number']); ?></td><td><?php echo $escape($invoice['period_start']); ?> – <?php echo $escape($invoice['period_end']); ?></td><td><?php echo $escape(\TomFMC\Billing\Money::formatPence((int)$invoice['total_pence'])); ?></td><td><?php echo $escape($invoice['status']); ?></td><td><?php if(in_array($invoice['status'],['issued','paid','overdue'],true)): ?><a href="?invoice_pdf=<?php echo (int)$invoice['id']; ?>">Download PDF</a><?php endif; ?></td></tr><?php endforeach; ?>
<?php if(!$data['invoices']): ?><tr><td colspan="5">No invoices available.</td></tr><?php endif; ?></tbody></table></section>
<section class="panel"><h2>Top-up requests</h2><table><thead><tr><th>Date</th><th>Amount</th><th>Status</th><th>Reference</th></tr></thead><tbody>
<?php foreach($data['payments'] as $payment): ?><tr><td><?php echo $escape($payment['created_at']); ?></td><td><?php echo $escape(\TomFMC\Billing\Money::formatPence((int)$payment['amount_pence'])); ?></td><td><?php echo $escape($payment['status']); ?></td><td><?php echo $escape($payment['external_reference']); ?></td></tr><?php endforeach; ?>
<?php if(!$data['payments']): ?><tr><td colspan="4">No top-up requests found.</td></tr><?php endif; ?></tbody></table></section>
<section class="panel"><h2>Account statement</h2><form method="get"><label>From <input type="date" name="from" value="<?php echo gmdate('Y-m-01'); ?>" required></label> <label>To <input type="date" name="to" value="<?php echo gmdate('Y-m-d'); ?>" required></label> <button name="statement_pdf" value="1">Download statement PDF</button></form></section>
<section class="panel"><h2>Subscriptions</h2><table><thead><tr><th>Package</th><th>Status</th><th>Period</th><th>Next renewal</th></tr></thead><tbody>
<?php foreach($data['subscriptions'] as $sub): ?><tr><td><?php echo $escape($sub['plan_name']); ?></td><td><?php echo $escape($sub['status']); ?></td><td><?php echo $escape($sub['period_start']); ?> – <?php echo $escape($sub['period_end']); ?></td><td><?php echo $escape($sub['next_billing_date']); ?></td></tr><?php endforeach; ?>
<?php if(!$data['subscriptions']): ?><tr><td colspan="4">No active subscription.</td></tr><?php endif; ?></tbody></table></section>
<?php endif; ?></main><script src="https://js.sumup.com/swift-checkout/v1/sdk.js"></script>
<script>
(function () {
  const root = document.getElementById('sumup-wallet-area');
  if (!root) return;
  const message = document.getElementById('sumup-wallet-message');
  const container = document.getElementById('sumup-wallet-buttons');
  const amountInput = document.getElementById('sumup-wallet-amount');
  const publicKey = root.dataset.publicKey || '';
  const csrf = root.dataset.csrf || '';
  const say = (value) => { message.textContent = value; };
  if (!publicKey.startsWith('sup_pk_')) {
    say('Wallet checkout is not configured yet. SumUp Hosted Checkout remains available.');
    return;
  }
  if (!window.SumUp || !window.SumUp.SwiftCheckout) {
    say('SumUp wallet checkout could not load. Please use the standard SumUp checkout.');
    return;
  }
  const client = new window.SumUp.SwiftCheckout(publicKey);
  const availabilityRequest = client.paymentRequest({
    countryCode: 'GB',
    locale: 'en-GB',
    total: { label: 'Telephone credit', amount: { currency: 'GBP', value: '10.00' } }
  });
  availabilityRequest.canMakePayment().then((available) => {
    if (!available) {
      say('Apple Pay and Google Pay are not available in this browser or merchant configuration.');
      return;
    }
    return availabilityRequest.availablePaymentMethods().then((methods) => {
      const wallets = methods.filter((method) => ['apple_pay', 'google_pay'].includes(method.id));
      if (!wallets.length) {
        say('This SumUp merchant has not enabled Apple Pay or Google Pay for this checkout.');
        return;
      }
      const buttons = client.elements({ label: 'pay' });
      buttons.onSubmit(async (paymentMethodEvent) => {
        try {
          const amount = amountInput.value.trim();
          if (!/^(?:[1-9]\d{0,2})(?:\.\d{1,2})?$/.test(amount) || Number(amount) < 1 || Number(amount) > 500) {
            throw new Error('Enter a top-up between £1.00 and £500.00.');
          }
          const request = client.paymentRequest({
            countryCode: 'GB',
            locale: 'en-GB',
            total: { label: 'Tom FreePBX telephone credit', amount: { currency: 'GBP', value: Number(amount).toFixed(2) } }
          });
          const paymentResponse = await request.show(paymentMethodEvent);
          const createData = new FormData();
          createData.append('_csrf', csrf);
          createData.append('action', 'sumup_wallet_create');
          createData.append('wallet_amount', amount);
          const createResponse = await fetch('portal.php', { method: 'POST', body: createData, credentials: 'same-origin' });
          const created = await createResponse.json();
          if (!createResponse.ok || !created.ok) throw new Error(created.message || 'Unable to prepare the wallet payment.');
          const result = await client.processCheckout(created.checkout_id, paymentResponse);
          if (!result || result.status !== 'PAID') throw new Error((result && result.message) || 'The wallet payment was not completed.');
          const confirmData = new FormData();
          confirmData.append('_csrf', csrf);
          confirmData.append('action', 'sumup_wallet_confirm');
          confirmData.append('checkout_id', created.checkout_id);
          const confirmResponse = await fetch('portal.php', { method: 'POST', body: confirmData, credentials: 'same-origin' });
          const confirmed = await confirmResponse.json();
          if (!confirmResponse.ok || !confirmed.ok) throw new Error(confirmed.message || 'Payment is awaiting server verification. Refresh your purchase history shortly.');
          say('Payment verified. Your voucher is ready.');
          window.location.reload();
        } catch (error) {
          say(error && error.message ? error.message : 'Wallet payment could not be completed. You can try again or use SumUp Hosted Checkout.');
        }
      });
      buttons.mount({ paymentMethods: wallets, container: container });
      say('Choose Apple Pay or Google Pay. Only wallet methods enabled and available for this device are shown.');
    });
  }).catch(() => say('Wallet availability could not be checked. Please use SumUp Hosted Checkout.'));
})();
</script>
</body></html>
