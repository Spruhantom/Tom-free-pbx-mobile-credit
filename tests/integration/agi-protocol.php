<?php
declare(strict_types=1);

/**
 * Local AGI wire-protocol smoke tests. These tests do not load FreePBX,
 * connect to Asterisk, or touch a billing database.
 */
$root = dirname(__DIR__, 2);
$agi = $root . '/agi/tomfmc-agi-v2.php';

$run = static function (array $environment, array $responses) use ($agi): array {
    $input = implode("\n", $environment) . "\n\n" . implode("\n", $responses) . "\n";
    $pipes = [];
    $process = proc_open([PHP_BINARY, $agi], [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start the AGI protocol smoke test.');
    }
    fwrite($pipes[0], $input);
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return ['exit' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
};

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$emergency = $run([
    'agi_request: agi://localhost/test',
    'agi_channel: PJSIP/test-00000001',
    'agi_uniqueid: 1700000000.1',
    'agi_arg_1: authorize',
    'agi_arg_2: 100',
    'agi_arg_3: 999',
    'agi_arg_4: 1700000000.1',
    'agi_arg_5: 3600',
], ['200 result=1', '200 result=1', '200 result=1']);

$assert($emergency['exit'] === 0, 'Emergency bypass should exit successfully.');
$assert(str_contains($emergency['stdout'], 'SET VARIABLE TOMFMC_AUTHORIZED "1"'), 'Emergency call must be authorised.');
$assert(str_contains($emergency['stdout'], 'SET VARIABLE TOMFMC_EMERGENCY_BYPASS "1"'), 'Emergency bypass marker must be set.');
$assert(str_contains($emergency['stdout'], 'SET VARIABLE TOMFMC_MAX_DURATION "0"'), 'Emergency bypass must not apply a billing timeout.');
$assert(!str_contains($emergency['stderr'], 'FreePBX bootstrap'), 'Emergency bypass must not load the FreePBX/database bootstrap.');

$unknown = $run([
    'agi_request: agi://localhost/test',
    'agi_channel: PJSIP/test-00000002',
    'agi_uniqueid: 1700000000.2',
    'agi_arg_1: invalid-command',
], ['200 result=1']);

$assert($unknown['exit'] !== 0, 'Unknown AGI operation must fail closed.');
$assert(str_contains($unknown['stdout'], 'SET VARIABLE TOMFMC_SETTLED "0"'), 'Unknown AGI operation must not report successful settlement.');

echo "OK: {$assertions} AGI protocol assertions passed\n";
