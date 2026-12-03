<?php

declare(strict_types=1);

namespace App\Modules\Transport\Support;

use App\Shared\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The log of corrections in Transport (user, 2026-12-03): each edit, cancel
 * or reopen with its reason and every field's old → new value.
 */
final class TransportCorrections
{
    /**
     * @param  array<string, mixed>  $before  the fields as they were
     * @param  array<string, mixed>  $after  the same fields now
     */
    public static function log(string $entity, string $id, ?string $ref, string $action, string $reason, array $before = [], array $after = [], ?string $user = null): void
    {
        $changes = [];
        foreach ($after as $field => $value) {
            $old = $before[$field] ?? null;
            if (self::text($old) !== self::text($value)) {
                $changes[$field] = [self::text($old), self::text($value)];
            }
        }
        DB::table('tms_corrections')->insert([
            'id' => (string) Str::ulid(), 'company_id' => app(TenantContext::class)->companyId(), 'entity' => $entity, 'entity_id' => $id, 'ref' => $ref,
            'action' => $action, 'reason' => $reason, 'changes' => $changes === [] ? null : json_encode($changes, JSON_UNESCAPED_UNICODE), 'user_id' => $user, 'created_at' => now(),
        ]);
    }

    /** @return list<array<string, mixed>> newest first */
    public static function history(string $entity, string $id): array
    {
        return DB::table('tms_corrections as c')->leftJoin('users as u', 'u.id', '=', 'c.user_id')
            ->where('c.company_id', app(TenantContext::class)->companyId())->where('c.entity', $entity)->where('c.entity_id', $id)
            ->orderByDesc('c.created_at')->orderByDesc('c.id')->get(['c.action', 'c.reason', 'c.changes', 'c.created_at', 'u.name as by'])
            ->map(fn ($c): array => ['action' => $c->action, 'reason' => $c->reason, 'changes' => $c->changes ? json_decode($c->changes, true) : [],
                'by' => $c->by, 'at' => TransportTime::field(CarbonImmutable::parse($c->created_at, 'UTC'))])->all();
    }

    /** A value as the log shows it: dates and times as read, numbers without trailing zeros, lists as JSON. */
    private static function text(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        if ($v instanceof \DateTimeInterface) {
            return TransportTime::field(CarbonImmutable::instance($v));
        }
        if (is_array($v)) {
            return json_encode($v, JSON_UNESCAPED_UNICODE);
        }
        if (is_numeric($v)) {
            return rtrim(rtrim(number_format((float) $v, 3, '.', ''), '0'), '.');
        }

        return (string) $v;
    }
}
