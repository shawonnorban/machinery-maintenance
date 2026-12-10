<?php

declare(strict_types=1);

namespace App\Modules\OrderSummary\Support;

use App\Shared\Formula\FormulaSet;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Column Access (user, 2026-12-05): what each person may do with each column
 * of Order Summary (`os`) and Dev Sample Status (`ds`) — none (hidden), view
 * or edit. A Column Access profile, given to a person in Merchandising Team,
 * names groups and columns; a column it does not name, or a column added
 * later, stays editable. A profile wins over the Column Setup role grants,
 * which still apply to anyone without one. Team heads, department heads and
 * those who set the sheet's columns up (admins) are never limited. A formula
 * that reads a hidden column is hidden too — its figure would give the hidden
 * one away; formula and system columns are at most view-only.
 */
final class ColumnProfiles
{
    public const SHEETS = ['os' => 'ordersummary', 'ds' => 'devsample'];

    public const LEVELS = ['none', 'view', 'edit'];

    /** The profile limiting this person on a sheet, or null when nothing does. @return array{groups: array<string, string>, columns: array<string, string>}|null */
    public static function for(string $sheet, string $companyId, string $userId): ?array
    {
        $profileId = DB::table('os_column_profile_users')->where('company_id', $companyId)->where('sheet', $sheet)->where('user_id', $userId)->value('profile_id');
        if (! $profileId || self::unlimited($sheet, $companyId, $userId)) {
            return null;
        }
        $g = json_decode((string) DB::table('os_column_profiles')->where('id', $profileId)->value('grants'), true) ?: [];

        return ['groups' => (array) ($g['groups'] ?? []), 'columns' => (array) ($g['columns'] ?? [])];
    }

    /** Team and department heads, and those who set the sheet's columns up, see and edit every column. */
    public static function unlimited(string $sheet, string $companyId, string $userId): bool
    {
        $leads = DB::table('os_teams')->where('company_id', $companyId)->where('active', true)->where('team_head_id', $userId)->exists()
            || DB::table('os_department_heads')->where('company_id', $companyId)->where('user_id', $userId)->exists();
        if ($leads) {
            return true;
        }

        return DB::table('user_roles')->where('user_roles.company_id', $companyId)->where('user_roles.user_id', $userId)
            ->join('role_has_permissions', 'role_has_permissions.role_id', '=', 'user_roles.role_id')
            ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
            ->where('permissions.name', self::SHEETS[$sheet].'.columns.manage')->exists();
    }

    /**
     * Every column's level for one person.
     *
     * @param  Collection<int, object>  $columns  the sheet's columns (key, group_id, type, role_access)
     * @param  Collection<int, object>  $groups
     * @param  array<int|string, true>|null  $roles  the person's role ids (null = no person: everything)
     * @param  array{groups: array<string, string>, columns: array<string, string>}|null  $profile
     * @return array<string, string> column key => none | view | edit
     */
    public static function levels(Collection $columns, Collection $groups, FormulaSet $formulas, ?array $roles, ?array $profile): array
    {
        $codes = $groups->pluck('code', 'id');
        $out = [];
        foreach ($columns as $c) {
            $grant = self::roleGrant($c->role_access, $roles);
            if ($profile !== null) {
                $level = $profile['columns'][$c->key] ?? $profile['groups'][(string) ($codes[$c->group_id] ?? '')] ?? 'edit';
                $grant = in_array($level, self::LEVELS, true) ? $level : 'edit';
            }
            $out[$c->key] = $grant;
        }
        // A formula over a hidden column is hidden (working order: what it reads is settled first).
        foreach ($formulas->keys() as $key) {
            if (($out[$key] ?? 'none') !== 'none' && array_any($formulas->refs($key), fn ($r) => ($out[$r] ?? 'edit') === 'none')) {
                $out[$key] = 'none';
            }
        }
        foreach ($columns as $c) {
            if ($out[$c->key] === 'edit' && ($formulas->isFormula($c->key) || $c->type === 'system')) {
                $out[$c->key] = 'view';
            }
        }

        return $out;
    }

    /** Column Setup's role grants: with several roles the widest wins; a role the column does not name keeps edit. */
    private static function roleGrant(?array $access, ?array $roles): string
    {
        if ($roles === null || empty($access)) {
            return 'edit';
        }
        $grant = 'none';
        $rank = ['none' => 0, 'view' => 1, 'edit' => 2];
        foreach ($access as $role => $g) {
            if (isset($roles[(string) $role]) && ($rank[(string) $g] ?? 0) > $rank[$grant]) {
                $grant = (string) $g;
            }
        }

        return array_diff_key($roles, $access) !== [] ? 'edit' : $grant;
    }

    /**
     * A profile's grants as sent from Column Access: known groups and
     * columns, known levels; "edit" is the default and is not kept.
     *
     * @param  list<string>  $groupCodes
     * @param  list<string>  $columnKeys
     * @return array{groups: array<string, string>, columns: array<string, string>}
     */
    public static function clean(array $raw, array $groupCodes, array $columnKeys): array
    {
        $pick = function ($list, array $known, bool $keepEdit): array {
            $out = [];
            foreach ((array) $list as $k => $level) {
                if (in_array((string) $k, $known, true) && in_array($level, self::LEVELS, true) && ($keepEdit || $level !== 'edit')) {
                    $out[(string) $k] = $level;
                }
            }

            return $out;
        };

        // A column set to edit under a hidden or view-only group is kept: it opens that one column.
        return ['groups' => $pick($raw['groups'] ?? [], $groupCodes, false), 'columns' => $pick($raw['columns'] ?? [], $columnKeys, true)];
    }
}
