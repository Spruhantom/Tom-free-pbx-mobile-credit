<?php
declare(strict_types=1);

namespace TomFMC\Billing;

use InvalidArgumentException;

final class PlanValidator
{
    private const TYPES = ['minute_bundle', 'unlimited'];

    /**
     * Validate a monthly plan payload before persistence.
     * Unlimited is never interpreted as unlimited-to-everywhere: destination
     * classes must be explicitly listed.
     */
    public static function validate(array $plan): array
    {
        $type = $plan['plan_type'] ?? '';
        if (!in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException('Plan type must be minute_bundle or unlimited.');
        }

        $price = filter_var($plan['price_pence'] ?? null, FILTER_VALIDATE_INT);
        if ($price === false || $price < 0) {
            throw new InvalidArgumentException('Monthly price must be a non-negative integer number of pence.');
        }

        $increment = filter_var($plan['billing_increment_seconds'] ?? 60, FILTER_VALIDATE_INT);
        if ($increment === false || $increment < 1 || $increment > 3600) {
            throw new InvalidArgumentException('Billing increment must be between 1 and 3600 seconds.');
        }

        $destinations = $plan['included_destinations'] ?? [];
        if (!is_array($destinations) || $destinations === []) {
            throw new InvalidArgumentException('At least one destination class must be explicitly included.');
        }

        foreach ($destinations as $destination) {
            if (!is_string($destination) || !preg_match('/^[a-z][a-z0-9_]{1,39}$/', $destination)) {
                throw new InvalidArgumentException('Destination classes must use lowercase letters, numbers and underscores.');
            }
        }

        $minutes = $plan['included_minutes'] ?? null;
        if ($type === 'minute_bundle') {
            $minutes = filter_var($minutes, FILTER_VALIDATE_INT);
            if ($minutes === false || $minutes < 1) {
                throw new InvalidArgumentException('Minute bundles require a positive included-minutes allowance.');
            }
        } else {
            $minutes = null;
        }

        return [
            'plan_type' => $type,
            'price_pence' => $price,
            'billing_increment_seconds' => $increment,
            'included_minutes' => $minutes,
            'included_destinations' => array_values(array_unique($destinations)),
        ];
    }
}
