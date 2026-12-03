<?php

declare(strict_types=1);

namespace App\Modules\Transport\Support;

/**
 * The fixed choices of Transport (AnnotechERP 39): what the code acts on, so
 * they are not master lists. Labels come from lang/transport.php `opt.*`.
 */
final class TransportLists
{
    public const CATEGORIES = ['SEDAN', 'JEEP', 'MICROBUS', 'PICKUP', 'BUS', 'TRUCK', 'COVERED_VAN', 'MOTORCYCLE', 'OTHER'];

    /** The licence a vehicle of the category asks of its driver by default (BRTA: light / medium / heavy). */
    public const CATEGORY_LICENCE = [
        'SEDAN' => 'LIGHT', 'JEEP' => 'LIGHT', 'MICROBUS' => 'LIGHT', 'PICKUP' => 'LIGHT', 'MOTORCYCLE' => 'LIGHT', 'OTHER' => 'LIGHT',
        'BUS' => 'HEAVY', 'TRUCK' => 'HEAVY', 'COVERED_VAN' => 'MEDIUM',
    ];

    public const OWNERSHIP = ['OWN', 'RENTAL'];

    public const FUELS = ['OCTANE', 'PETROL', 'DIESEL', 'CNG', 'LPG', 'ELECTRIC', 'HYBRID'];

    public const LICENCE_CLASSES = ['LIGHT', 'MEDIUM', 'HEAVY'];

    /** Who pays a traffic fine of the vehicle — set on the vehicle (user, 2026-12-02). */
    public const FINE_PAYERS = ['COMPANY', 'DRIVER', 'VENDOR'];

    public const VEHICLE_STATUSES = ['AVAILABLE', 'MAINTENANCE', 'INACTIVE', 'DISPOSED'];

    public const PAPER_TYPES = ['REGISTRATION', 'FITNESS', 'TAX_TOKEN', 'INSURANCE', 'ROUTE_PERMIT'];

    public const COMPONENT_KINDS = ['TYRE', 'BATTERY'];

    public const DRIVER_TYPES = ['COMPANY', 'RENTAL'];

    /** How a rental vehicle is billed — the user picks per contract (2026-12-02). */
    public const BILLING_TYPES = ['KM', 'DAY', 'MONTHLY', 'TRIP'];

    /** Days before expiry a paper or licence counts as due. */
    public const DUE_DAYS = 30;

    /** EXPIRED, DUE (within DUE_DAYS) or OK; null without a date. */
    public static function dueState(?\DateTimeInterface $expiry): ?string
    {
        if ($expiry === null) {
            return null;
        }
        $days = self::daysLeft($expiry);

        return $days < 0 ? 'EXPIRED' : ($days <= self::DUE_DAYS ? 'DUE' : 'OK');
    }

    public static function daysLeft(\DateTimeInterface $expiry): int
    {
        $today = new \DateTimeImmutable('today', new \DateTimeZone('Asia/Dhaka'));
        $day = new \DateTimeImmutable($expiry->format('Y-m-d'), new \DateTimeZone('Asia/Dhaka'));

        return (int) $today->diff($day)->format('%r%a');
    }

    /** "dm gha 22 1042" and "DM-GHA-22-1042" are the same vehicle. */
    public static function regNo(string $value): string
    {
        return trim((string) preg_replace('/[\s_\-]+/', '-', strtoupper(trim($value))), '-');
    }
}
