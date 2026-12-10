<?php

declare(strict_types=1);

namespace App\Modules\Transport\Support;

use App\Modules\Api\Support\TokenHandle;
use App\Modules\Identity\Actions\ManageCompanyUser;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserRole;
use App\Modules\Identity\Support\RoleProvisioner;
use App\Modules\QualityTally\Support\QtPins;
use App\Modules\Tenancy\Models\Company;
use App\Modules\Transport\Models\TmsDriver;
use App\Shared\Http\Api\ApiException;
use App\Shared\Http\Api\ErrorCode;
use App\Shared\Scopes\TenantScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * The drivers' app (AnnotechERP 39, step 4; plan §11.1): who may sign in and
 * what his token opens.
 *
 *  - Transport gives a driver a PIN (Drivers → App PIN). He gets a login of
 *    his own holding only the Driver role (`transport.trip`) — a company
 *    driver's existing login, when he has one, gains the role instead. A
 *    driver's login takes no user seat, like a supplier's portal login.
 *  - He signs in with the Company Code, his driver ID and the PIN; the token
 *    carries his driver id and opens only the app's routes, and only while
 *    he is an active driver with app access.
 *  - Taking the access away (or a new PIN) ends every session of his.
 */
final class TransportDriverApp
{
    public const ROLE = 'DRIVER';

    /** Wrong PINs before the driver ID is held for LOCK_SECONDS. */
    public const TRIES = 5;

    public const LOCK_SECONDS = 900;

    public const TOKEN_DAYS = 30;

    /** The routes a driver's token opens; every other one refuses it, permission or not. */
    // Chat too, as every user has it (user, 2026-12-02).
    private const ROUTES = ['api.v1.auth.me', 'api.v1.auth.permissions', 'api.v1.transport.mobile.*', 'api.v1.chat.*', 'api.v1.broadcasting.auth',
        // His phone's token for push notifications, and his bell (2026-12-03).
        'api.v1.push-devices.*', 'api.v1.notifications.*'];

    /** Sets the driver's PIN (given by Transport: he is asked to change it), making his login when he has none. */
    public static function grant(TmsDriver $driver, string $pin, ?string $by): void
    {
        if (QtPins::weak($pin)) {
            throw ValidationException::withMessages(['pin' => __('transport.app.v.weak_pin')]);
        }
        DB::transaction(function () use ($driver, $pin, $by): void {
            $user = $driver->user_id ? User::query()->find($driver->user_id) : null;
            $user ??= self::employeeUser($driver) ?? self::makeUser($driver, $by);
            $role = RoleProvisioner::resolve(self::ROLE, (string) $driver->company_id) ?? throw new \RuntimeException('Driver role missing');
            $has = UserRole::withoutGlobalScope(TenantScope::class)->where('company_id', $driver->company_id)->where('user_id', $user->id)->where('role_id', $role->id)->exists();
            if (! $has) {
                app(ManageCompanyUser::class)->addRole($user, (string) $role->id, null);
            }
            $driver->forceFill(['user_id' => $user->id, 'pin_hash' => Hash::make($pin), 'pin_default' => true, 'pin_set_at' => now()])->save();
            self::endSessions($driver);
        });
    }

    /** Takes the app away: no PIN, no session. The login stays, holding nothing new. */
    public static function revoke(TmsDriver $driver): void
    {
        $driver->forceFill(['pin_hash' => null, 'pin_default' => true, 'pin_set_at' => null])->save();
        self::endSessions($driver);
    }

    public static function matches(?TmsDriver $driver, string $pin): bool
    {
        return $driver !== null && $driver->pin_hash !== null && Hash::check($pin, $driver->pin_hash);
    }

    /** The driver by Company Code and driver ID — his driver code, or a company driver's HR employee code. */
    public static function find(Company $company, string $driverId): ?TmsDriver
    {
        $id = Str::upper(trim($driverId));
        $q = fn () => TmsDriver::query()->withoutGlobalScope(TenantScope::class)->where('company_id', $company->id);

        return $q()->whereRaw('upper(driver_code) = ?', [$id])->first()
            ?? $q()->whereIn('employee_id', DB::table('hr_employees')->where('company_id', $company->id)->whereRaw('upper(employee_code) = ?', [$id])->pluck('id'))->first();
    }

    /**
     * The driver records a login drives as: linked to it (the app's login), or
     * a company driver whose HR employee the login is.
     *
     * @return list<string>
     */
    public static function driverIds(?string $userId, string $companyId): array
    {
        if (! $userId) {
            return [];
        }
        $me = TransportTime::employeeOf($userId, $companyId);

        return DB::table('tms_drivers')->where('company_id', $companyId)
            ->where(fn ($q) => $q->where('user_id', $userId)->when($me, fn ($w) => $w->orWhere('employee_id', $me->id)))
            ->pluck('id')->all();
    }

    public static function endSessions(TmsDriver $driver): void
    {
        PersonalAccessToken::query()->where('tms_driver_id', $driver->id)->delete();
    }

    /** A driver's token, on every request: only the app's routes, and only while he may still use it. */
    public static function assertSession(TokenHandle $token, ?string $route): void
    {
        $driver = TmsDriver::query()->withoutGlobalScope(TenantScope::class)->find($token->transportDriverId());
        if ($driver === null || ! $driver->active || $driver->pin_hash === null || $driver->user_id !== $token->userId()) {
            throw ApiException::of(ErrorCode::UNAUTHENTICATED);
        }
        if ($route === null || ! Str::is(self::ROUTES, $route)) {
            throw ApiException::of(ErrorCode::FORBIDDEN);
        }
    }

    /** A company driver's own login, found by his HR employee code. */
    private static function employeeUser(TmsDriver $driver): ?User
    {
        if (! $driver->employee_id) {
            return null;
        }
        $code = DB::table('hr_employees')->where('id', $driver->employee_id)->value('employee_code');

        return $code ? User::query()->where('employee_code', $code)->whereNull('deleted_at')
            ->whereIn('id', DB::table('company_users')->where('company_id', $driver->company_id)->pluck('user_id'))->first() : null;
    }

    /** A login of his own for the app: no e-mail that reaches anyone, a password nobody knows. */
    private static function makeUser(TmsDriver $driver, ?string $by): User
    {
        $company = Str::lower((string) DB::table('companies')->where('id', $driver->company_id)->value('code'));
        $email = 'driver.'.Str::lower(Str::slug((string) ($driver->driver_code ?: $driver->id))).'.'.$company.'@drivers.invalid';
        $role = RoleProvisioner::resolve(self::ROLE, (string) $driver->company_id) ?? throw new \RuntimeException('Driver role missing');
        ['user' => $user] = app(ManageCompanyUser::class)->invite([
            'name' => $driver->name, 'email' => $email, 'phone' => $driver->phone, 'password' => Str::password(32), 'locale' => 'bn',
            'user_type' => 'EXTERNAL', 'must_change_password' => false, 'changed_by' => $by,
        ], [$role->id], null);

        return $user;
    }
}
