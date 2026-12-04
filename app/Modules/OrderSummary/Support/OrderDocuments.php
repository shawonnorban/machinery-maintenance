<?php

declare(strict_types=1);

namespace App\Modules\OrderSummary\Support;

use App\Modules\Identity\Models\User;
use App\Modules\OrderSummary\Models\OsOrder;
use App\Shared\Files\Models\FileAttachment;
use App\Shared\Scopes\TenantScope;
use Illuminate\Support\Facades\Storage;

/**
 * An order's Document column (user, 2026-12-04): its files — Tech Pack,
 * Measurement Spec, the sample comments e-mails, Costing and the rest — each
 * under one of the names of the OS_DOCUMENT_TYPE list, several to a name.
 *
 * Kept in the order's values as `documents`: a list of {kind, file_id, name,
 * size, mime, by, by_name, at}. A file is uploaded on its own first (an
 * `os_document` file of the company) and only then named on an order: on a
 * new order with the row's other cells, on a saved one at once. The sheet's
 * own saves never change the list — once an order is saved its files are
 * added to, opened, and removed only by an admin
 * (`ordersummary.document.delete`).
 */
final class OrderDocuments
{
    public const KEY = 'documents';

    public const ATTACHABLE = 'os_document';

    public const LOOKUP = 'OS_DOCUMENT_TYPE';

    public const DELETE_PERMISSION = 'ordersummary.document.delete';

    /** The names a file goes under, as the list starts (the lookup can be changed later). */
    public const KINDS = [
        'Tech Pack', 'Tech Pack Revised 1', 'Tech Pack Revised 2', 'Tech Pack Revised 3',
        'Measurement Spec', 'Measurement Spec Revised 1', 'Measurement Spec Revised 2', 'Measurement Spec Revised 3',
        'Proto/1st Sample Comments (Email)', 'Strike Off Comments (Email)', 'Fit Sample Comments (Email)', 'PP/GSS Sample Comments (Email)',
        'Costing', 'Costing Revised 1', 'Other 1', 'Other 2', 'Other 3',
    ];

    /** One file at most (user, 2026-12-04): a tech pack can be big. The rest of the system keeps its 10 MB. */
    public const MAX_BYTES = 250 * 1024 * 1024;

    /** PDF, pictures, Excel, Word and e-mails (.eml / .msg); an .eml may sniff as plain text. */
    public const TYPES = [
        'application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/gif',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/msword',
        'message/rfc822', 'application/vnd.ms-outlook', 'application/CDFV2', 'application/x-ole-storage',
    ];

    /** The file picker's accept list. */
    public const EXTENSIONS = ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'heic', 'gif', 'xlsx', 'xls', 'docx', 'doc', 'eml', 'msg'];

    /** @return list<string> the names, as the company's list holds them (the starting list while it has none) */
    public static function kinds(Sheet $sheet): array
    {
        $names = array_column($sheet->options('lookup:'.self::LOOKUP), 'value');

        return $names !== [] ? $names : self::KINDS;
    }

    /** One file as the order keeps it. @return array<string, mixed> */
    public static function entry(FileAttachment $file, string $kind, ?string $by, ?string $at = null): array
    {
        return [
            'kind' => $kind, 'file_id' => $file->id, 'name' => $file->original_name, 'size' => (int) $file->size_bytes, 'mime' => $file->mime_type,
            'by' => $by, 'by_name' => $by ? (string) (User::query()->whereKey($by)->value('name') ?? '') : '', 'at' => $at ?? now()->toIso8601String(),
        ];
    }

    /**
     * A new order's list as the sheet sent it: only the company's own uploaded
     * Document files, under a name of the list, each once — and none another
     * order already names (a copied or re-ordered row starts without them).
     *
     * @return list<array<string, mixed>>|null
     */
    public static function clean(mixed $raw, Sheet $sheet, callable $fail): ?array
    {
        if ($raw === null || $raw === '' || $raw === []) {
            return null;
        }
        if (! is_array($raw)) {
            $fail('documents');
        }
        $kinds = self::kinds($sheet);
        $wanted = [];
        foreach ($raw as $item) {
            $id = is_array($item) ? (string) ($item['file_id'] ?? '') : '';
            $kind = is_array($item) ? trim((string) ($item['kind'] ?? '')) : '';
            if (strlen($id) !== 26 || ! in_array($kind, $kinds, true)) {
                $fail('documents');
            }
            $wanted[$id] = ['kind' => $kind, 'by' => $item['by'] ?? null, 'at' => $item['at'] ?? null];
        }
        $files = FileAttachment::query()->whereKey(array_keys($wanted))->where('attachable_type', self::ATTACHABLE)->get()->keyBy('id');
        $out = [];
        foreach ($wanted as $id => $w) {
            $file = $files[$id] ?? null;
            if (! $file || self::named($id)) {
                continue;
            }
            $out[] = self::entry($file, $w['kind'], $file->uploaded_by, is_string($w['at']) ? $w['at'] : null);
        }

        return $out === [] ? null : $out;
    }

    /**
     * A saved order's list as the sheet's Save sent it (user, 2026-12-04: files added on a row in Bulk Edit
     * are saved — and logged — with the row's other changes). Entries already saved stay exactly as they
     * were; a new one must be an uploaded Document file no other order names; one left out is a removal,
     * an admin's alone.
     *
     * @param  list<array<string, mixed>>  $old  the order's list now
     * @return array{0: list<array<string, mixed>>|null, 1: list<array<string, mixed>>, 2: list<array<string, mixed>>} the list, what was added, what was removed
     */
    public static function merge(array $old, mixed $raw, string $orderId, Sheet $sheet, bool $canDelete, callable $fail): array
    {
        if ($raw !== null && $raw !== '' && ! is_array($raw)) {
            $fail('documents');
        }
        $byId = collect($old)->keyBy('file_id');
        $sent = [];
        foreach ((array) $raw as $item) {
            $id = is_array($item) ? (string) ($item['file_id'] ?? '') : '';
            if (strlen($id) !== 26) {
                $fail('documents');
            }
            $sent[$id] = $item;
        }
        $removed = $byId->reject(fn ($e, $id) => isset($sent[$id]))->values()->all();
        if ($removed !== [] && ! $canDelete) {
            $fail('documents_locked');
        }
        $kinds = self::kinds($sheet);
        $added = [];
        $fresh = array_diff_key($sent, $byId->all());
        $files = $fresh === [] ? collect() : FileAttachment::query()->whereKey(array_keys($fresh))->where('attachable_type', self::ATTACHABLE)->get()->keyBy('id');
        foreach ($fresh as $id => $item) {
            $kind = trim((string) ($item['kind'] ?? ''));
            $file = $files[$id] ?? null;
            if (! $file || ! in_array($kind, $kinds, true) || self::named($id, $orderId)) {
                $fail('documents');
            }
            $added[] = self::entry($file, $kind, $file->uploaded_by, is_string($item['at'] ?? null) ? $item['at'] : null);
        }
        $list = [...$byId->filter(fn ($e, $id) => isset($sent[$id]))->values()->all(), ...$added];

        return [$list === [] ? null : $list, $added, $removed];
    }

    /** Whether any order (a deleted one too, of any company — file ids are unique) names this file. */
    public static function named(string $fileId, ?string $exceptOrder = null): bool
    {
        return OsOrder::withoutGlobalScope(TenantScope::class)->withTrashed()
            ->when($exceptOrder, fn ($q) => $q->whereKeyNot($exceptOrder))
            ->whereRaw('"values"->\''.self::KEY.'\' @> ?::jsonb', [json_encode([['file_id' => $fileId]])])
            ->exists();
    }

    /** How a file is written in the order's change log. @param  array<string, mixed>  $entry */
    public static function text(array $entry): string
    {
        return ($entry['kind'] ?? '').': '.($entry['name'] ?? '');
    }

    /** A file and its bytes gone. */
    public static function erase(FileAttachment $file): void
    {
        Storage::disk($file->disk)->delete($file->path);
        $file->delete();
    }
}
