#!/usr/bin/env php
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { fwrite(STDERR,"CLI only\n"); exit(64); }
if (!is_file('/etc/freepbx.conf')) { fwrite(STDERR,"FreePBX configuration not found at /etc/freepbx.conf\n"); exit(78); }
require_once '/etc/freepbx.conf';
require_once dirname(__DIR__) . '/lib/bootstrap.php';

$from = getenv('TOMFMC_BILLING_FROM') ?: '';
if (!filter_var($from,FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR,"Set TOMFMC_BILLING_FROM to the configured billing sender email.\n");
    exit(78);
}
try {
    $freepbx=\FreePBX::create();
    $service=new \TomFMC\Billing\BillingOperationsService($freepbx->Database);
    $result=$service->runDaily($from);
    fwrite(STDOUT,json_encode($result,JSON_THROW_ON_ERROR)."\n");
} catch (Throwable $e) {
    fwrite(STDERR,"Billing operations failed: ".$e->getMessage()."\n");
    exit(1);
}
