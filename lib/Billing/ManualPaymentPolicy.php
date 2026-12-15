<?php
declare(strict_types=1);

namespace TomFMC\Billing;

use DomainException;

/**
 * Manual payment state transitions. Approval must be performed by an
 * authenticated administrator in a future controller with CSRF protection.
 */
final class ManualPaymentPolicy
{
    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';

    public static function assertTransition(string $from, string $to): void
    {
        $allowed = [
            self::PENDING => [self::APPROVED, self::REJECTED],
            self::APPROVED => [],
            self::REJECTED => [],
        ];

        if (!in_array($to, $allowed[$from] ?? [], true)) {
            throw new DomainException('Invalid manual payment status transition.');
        }
    }

    public static function mayCreditBalance(string $status): bool
    {
        return $status === self::APPROVED;
    }
}
