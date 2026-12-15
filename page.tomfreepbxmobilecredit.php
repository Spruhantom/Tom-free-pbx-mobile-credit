<?php
if (!defined('FREEPBX_IS_AUTH')) {
    die('No direct script access allowed');
}
?>
<div class="container-fluid">
    <h1><?php echo htmlspecialchars(_('Tom FreePBX Mobile Credit'), ENT_QUOTES, 'UTF-8'); ?></h1>
    <div class="alert alert-info" role="status">
        <?php echo htmlspecialchars(_('The billing foundation is installed, but live call charging is not enabled in this version.'), ENT_QUOTES, 'UTF-8'); ?>
    </div>
    <h2><?php echo htmlspecialchars(_('Billing modes'), ENT_QUOTES, 'UTF-8'); ?></h2>
    <ul>
        <li><?php echo htmlspecialchars(_('PAYG prepaid credit with administrator-recorded payments.'), ENT_QUOTES, 'UTF-8'); ?></li>
        <li><?php echo htmlspecialchars(_('Monthly contracts with fixed-minute bundles or destination-scoped unlimited packages.'), ENT_QUOTES, 'UTF-8'); ?></li>
    </ul>
    <p><?php echo htmlspecialchars(_('Next: configure customer accounts, plans, manual payment approval and the immutable ledger.'), ENT_QUOTES, 'UTF-8'); ?></p>
</div>
