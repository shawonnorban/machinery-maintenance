<?php

declare(strict_types=1);

namespace App\Modules\Transport\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Transport's clock (plan 39/01 §3, the source's bug #1): the app runs in UTC
 * but every time a person types or reads — a departure, the end of duty, a
 * night bill's limit — is Dhaka time. Times come in as Dhaka local, are kept
 * in UTC, and are worked with in Dhaka. Also the running numbers
 * (TR-2612-0001) and who a signed-in user is in HR.
 */
final class TransportTime
{
    public const TZ = 'Asia/Dhaka';

    /** "2026-12-05T08:30" (Dhaka) → UTC. */
    public static function fromLocal(string $value): CarbonImmutable
    {
        return CarbonImmutable::parse($value, self::TZ)->utc();
    }

    public static function local(CarbonInterface $time): CarbonImmutable
    {
        return CarbonImmutable::instance($time)->setTimezone(self::TZ);
    }

    /** As the screens show and send it back: "2026-12-05T08:30". */
    public static function field(?CarbonInterface $time): ?string
    {
        return $time ? self::local($time)->format('Y-m-d\TH:i') : null;
    }

    public static function today(): string
    {
        return CarbonImmutable::now(self::TZ)->toDateString();
    }

    /**
     * The next number of a monthly series within the company: TR-2612-0001.
     *
     * @param  class-string<\Illuminate\Database\Eloquent\Model>  $model
     */
    public static function next(string $model, string $column, string $prefix): string
    {
        $stem = $prefix.'-'.CarbonImmutable::now(self::TZ)->format('ym').'-';
        $last = $model::query()->where($column, 'like', $stem.'%')->pluck($column)
            ->map(fn (string $v): int => (int) substr($v, strlen($stem)))->max() ?? 0;

        return $stem.str_pad((string) ($last + 1), 4, '0', STR_PAD_LEFT);
    }

    /** The HR employee a signed-in user is (users.employee_code), or null. */
    public static function employeeOf(?string $userId, string $companyId): ?object
    {
        if (! $userId) {
            return null;
        }
        $code = DB::table('users')->where('id', $userId)->value('employee_code');

        return $code ? DB::table('hr_employees')->where('company_id', $companyId)->where('employee_code', $code)->first(['id', 'employee_code', 'name', 'mobile', 'department_id']) : null;
    }

    /** The user who is a driver's HR employee (company drivers), for notices and the driver's own trips. */
    public static function userOfDriver(object $driver): ?string
    {
        // The app's own login first (rental drivers have no other).
        if (! empty($driver->user_id)) {
            return $driver->user_id;
        }
        if (empty($driver->employee_id)) {
            return null;
        }
        $code = DB::table('hr_employees')->where('id', $driver->employee_id)->value('employee_code');

        return $code ? DB::table('users')->where('employee_code', $code)->whereNull('deleted_at')->value('id') : null;
    }
}
