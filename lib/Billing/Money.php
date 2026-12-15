<?php
declare(strict_types=1);

namespace TomFMC\Billing;

use InvalidArgumentException;

/**
 * GBP monetary helpers. All persisted values are integer pence.
 */
final class Money
{
    public static function poundsToPence(string $amount): int
    {
        if (!preg_match('/^(0|[1-9][0-9]*)(?:\.([0-9]{1,2}))?$/', $amount, $matches)) {
            throw new InvalidArgumentException('Amount must be a non-negative GBP value with up to two decimal places.');
        }

        $pounds = (int) $matches[1];
        $fraction = isset($matches[2]) ? str_pad($matches[2], 2, '0') : '00';

        if ($pounds > intdiv(PHP_INT_MAX - (int) $fraction, 100)) {
            throw new InvalidArgumentException('Amount is too large.');
        }

        return ($pounds * 100) + (int) $fraction;
    }

    public static function formatPence(int $pence): string
    {
        $sign = $pence < 0 ? '-' : '';
        $absolute = abs($pence);

        return $sign . '£' . intdiv($absolute, 100) . '.' . str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT);
    }
}
