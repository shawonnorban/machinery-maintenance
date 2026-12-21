<?php

declare(strict_types=1);

namespace App\Modules\Mail\Console;

use App\Modules\Mail\Models\MailAttachment;
use App\Modules\Mail\Models\MailOutgoing;
use App\Modules\Mail\Models\MailSharedFile;
use App\Modules\Mail\Models\MailUpload;
use App\Shared\Scopes\TenantScope;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Nightly (Mail, AnnotechERP 40, step 2; user, 2026-12-05): attachments kept
 * on our disk longer than `webmail.attachment_days` (90) are removed from it;
 * the mail server still has them, and they open from there when clicked.
 */
class PruneMailAttachments extends Command
{
    protected $signature = 'mail:prune-attachments';

    protected $description = 'Remove mail attachments kept on disk past their days (Mail module).';

    public function handle(): int
    {
        $before = now()->subDays(max(1, (int) config('webmail.attachment_days', 90)));
        $disk = Storage::disk('local');
        $done = 0;
        MailAttachment::withoutGlobalScope(TenantScope::class)->where('state', 'STORED')->where('stored_at', '<', $before)
            ->select(['id', 'stored_path'])->chunkById(500, function ($rows) use ($disk, &$done): void {
                foreach ($rows as $row) {
                    if ($row->stored_path) {
                        $disk->delete($row->stored_path);
                    }
                }
                MailAttachment::withoutGlobalScope(TenantScope::class)->whereIn('id', $rows->pluck('id'))
                    ->update(['state' => 'REMOTE', 'stored_path' => null, 'stored_size' => null, 'stored_at' => null, 'updated_at' => now()]);
                $done += $rows->count();
            });
        // LIST (user, 2026-12-21): text and files live on the people's PCs. What an earlier ALL kept,
        // or a forward fetched, goes after a day.
        $listAccounts = DB::table('mail_accounts as a')->join('mail_hosts as h', 'h.id', '=', 'a.mail_host_id')->where('h.keep_mode', 'LIST')->pluck('a.id');
        $slimmed = 0;
        if ($listAccounts->isNotEmpty()) {
            MailAttachment::withoutGlobalScope(TenantScope::class)->where('state', 'STORED')->where('stored_at', '<', now()->subDay())
                ->whereIn('mail_message_id', DB::table('mail_messages')->whereIn('mail_account_id', $listAccounts)->select('id'))
                ->select(['id', 'stored_path'])->chunkById(500, function ($rows) use ($disk, &$done): void {
                    foreach ($rows as $row) {
                        $disk->delete((string) $row->stored_path);
                    }
                    MailAttachment::withoutGlobalScope(TenantScope::class)->whereIn('id', $rows->pluck('id'))
                        ->update(['state' => 'REMOTE', 'stored_path' => null, 'stored_size' => null, 'stored_at' => null, 'updated_at' => now()]);
                    $done += $rows->count();
                });
            DB::table('mail_messages')->whereIn('mail_account_id', $listAccounts)->where(fn ($w) => $w->whereNotNull('html_file')->orWhereNotNull('text_body'))
                ->whereNotNull('body_parts')->select(['id', 'html_file'])->orderBy('id')->chunkById(1000, function ($rows) use ($disk, &$slimmed): void {
                    foreach ($rows as $row) {
                        if ($row->html_file) {
                            $disk->delete($row->html_file);
                        }
                    }
                    DB::table('mail_messages')->whereIn('id', $rows->pluck('id'))->update(['html_file' => null, 'text_body' => null]);
                    $slimmed += $rows->count();
                });
        }
        // Step 4: sent mail's rows (the server's Sent has the copy), uploads no unsent mail uses, ended links.
        MailOutgoing::withoutGlobalScope(TenantScope::class)->where('status', 'SENT')->where('sent_at', '<', now()->subDays(30))->delete();
        MailSharedFile::withoutGlobalScope(TenantScope::class)->where('expires_at', '<', now())->delete();
        $kept = MailOutgoing::withoutGlobalScope(TenantScope::class)->whereIn('status', ['DRAFT', 'QUEUED', 'SENDING', 'FAILED'])->pluck('upload_ids')->flatten()->filter()->unique();
        $linked = MailSharedFile::withoutGlobalScope(TenantScope::class)->pluck('path')->unique();
        $uploads = 0;
        MailUpload::withoutGlobalScope(TenantScope::class)->where('created_at', '<', now()->subDays(31))->whereNotIn('id', $kept)
            ->chunkById(500, function ($rows) use ($disk, $linked, &$uploads): void {
                foreach ($rows as $row) {
                    if (! $linked->contains($row->path)) {
                        $disk->delete($row->path);
                    }
                    $row->delete();
                    $uploads++;
                }
            });
        $this->info("Removed {$done} attachment file(s) from disk, the kept text of {$slimmed} mail(s), and {$uploads} old upload(s).");

        return self::SUCCESS;
    }
}
