<?php

declare(strict_types=1);

namespace App\Modules\Mail\Support;

use App\Modules\Mail\Models\MailboxFolder;
use Illuminate\Support\Facades\DB;

/**
 * Each folder's own total and unread, kept on the folder so the folder tree
 * and the levels never count mail rows (Mail, AnnotechERP 40). Sync and every
 * click on the mail screen recount the folders they touched, in one query.
 */
final class FolderCounts
{
    /** @param iterable<string> $folderIds */
    public static function recount(iterable $folderIds): void
    {
        $ids = collect($folderIds)->filter()->unique()->values()->all();
        if ($ids === []) {
            return;
        }
        $counts = DB::table('mail_messages')->whereIn('mail_folder_id', $ids)->whereNull('hidden_at')->groupBy('mail_folder_id')
            ->selectRaw('mail_folder_id, count(*) as total, sum(case when is_read then 0 else 1 end) as unread')
            ->get()->keyBy('mail_folder_id');
        foreach ($ids as $id) {
            $row = $counts->get($id);
            MailboxFolder::query()->whereKey($id)->update(['local_messages' => (int) ($row->total ?? 0), 'local_unread' => (int) ($row->unread ?? 0), 'updated_at' => now()]);
        }
    }
}
