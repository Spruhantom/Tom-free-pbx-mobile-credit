#!/usr/bin/php -q
<?php
declare(strict_types=1);

/**
 * Read-only report of expired, unsettled call reservations.
 *
 * This tool deliberately does not refund PAYG balances or release contract
 * allowance. A reservation can only be reconciled after matching it to the
 * authoritative Asterisk CDR and confirming that the call has ended.
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(64);
}

$options = getopt('', ['json', 'limit:', 'help']);
if (isset($options['help'])) {
    echo "Usage: php bin/tomfmc-reconcile.php [--json] [--limit=100]\n";
    echo "Read-only report; no balances, allowances or reservation states are changed.\n";
    exit(0);
}

$limit = isset($options['limit']) ? filter_var($options['limit'], FILTER_VALIDATE_INT) : 100;
if ($limit === false || $limit < 1 || $limit > 1000) {
    fwrite(STDERR, "--limit must be an integer between 1 and 1000.\n");
    exit(64);
}

try {
    if (!is_file('/etc/freepbx.conf')) {
        throw new RuntimeException('FreePBX bootstrap missing.');
    }
    require_once '/etc/freepbx.conf';
    $moduleRoot = getenv('TOMFMC_MODULE_PATH') ?: '/var/www/html/admin/modules/tomfreepbxmobilecredit';
    if (!is_file($moduleRoot . '/lib/bootstrap.php')) {
        throw new RuntimeException('TomFMC module path is not configured.');
    }

    $freepbx = \\FreePBX::create();
    $pdo = $freepbx->Database;

    $summary = $pdo->query(
        "SELECT COUNT(*) AS stale_count,
                COALESCE(SUM(reserved_pence), 0) AS reserved_pence,
                COALESCE(SUM(reserved_seconds), 0) AS reserved_seconds
           FROM tomfmc_call_reservations
          WHERE state = 'authorised' AND expires_at < UTC_TIMESTAMP()"
    )->fetch(PDO::FETCH_ASSOC);

    $query = $pdo->prepare(
        "SELECT r.uniqueid, r.account_id, r.billing_type, r.source_extension,
                r.destination, r.destination_class, r.reserved_pence,
                r.reserved_seconds, r.expires_at, r.created_at,
                TIMESTAMPDIFF(SECOND, r.expires_at, UTC_TIMESTAMP()) AS expired_seconds
           FROM tomfmc_call_reservations r
          WHERE r.state = 'authorised' AND r.expires_at < UTC_TIMESTAMP()
          ORDER BY r.expires_at ASC
          LIMIT " . (int)$limit
    );
    $query->execute();
    $rows = $query->fetchAll(PDO::FETCH_ASSOC);

    if (isset($options['json'])) {
        echo json_encode([
            'generated_at_utc' => gmdate('c'),
            'read_only' => true,
            'stale_count' => (int)$summary['stale_count'],
            'reserved_pence_total' => (int)$summary['reserved_pence'],
            'reserved_seconds_total' => (int)$summary['reserved_seconds'],
            'truncated' => (int)$summary['stale_count'] > count($rows),
            'reservations' => $rows,
            'next_step' => 'Match each uniqueid to the authoritative Asterisk CDR before any manual reconciliation.',
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
    } else {
        printf(
            "Expired unsettled reservations: %d | reserved GBP: £%0.2f | reserved allowance: %d seconds\n",
            (int)$summary['stale_count'],
            ((int)$summary['reserved_pence']) / 100,
            (int)$summary['reserved_seconds']
        );
        if (!$rows) {
            echo "No expired unsettled reservations found.\n";
        } else {
            printf("%-34s %-8s %-12s %-18s %10s %10s %s\n",
                'Unique ID', 'Account', 'Billing', 'Extension', 'Pence', 'Seconds', 'Expired seconds');
            foreach ($rows as $row) {
                printf("%-34s %-8s %-12s %-18s %10d %10d %s\n",
                    substr((string)$row['uniqueid'], 0, 34),
                    (string)$row['account_id'],
                    (string)$row['billing_type'],
                    (string)$row['source_extension'],
                    (int)$row['reserved_pence'],
                    (int)$row['reserved_seconds'],
                    (string)$row['expired_seconds']
                );
            }
            if ((int)$summary['stale_count'] > count($rows)) {
                echo "Output truncated; increase --limit (maximum 1000) to inspect more rows.\n";
            }
            echo "WARNING: This report is read-only. Verify each call against Asterisk CDR before manual correction.\n";
        }
    }

    exit((int)$summary['stale_count'] > 0 ? 2 : 0);
} catch (Throwable $exception) {
    error_log('TomFMC reconciliation report failed: ' . $exception->getMessage());
    fwrite(STDERR, "Unable to produce reconciliation report. Check FreePBX database access and module configuration.\n");
    exit(1);
}
