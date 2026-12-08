<?php

declare(strict_types=1);

namespace App\Modules\Mail\Sync;

use App\Modules\Mail\Imap\ImapCommandFailed;
use App\Modules\Mail\Imap\ImapConnection;
use App\Modules\Mail\Models\MailAccount;
use App\Modules\Mail\Models\MailMessage;
use App\Modules\Mail\Models\MailPendingAction;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Takes what people did on the mail screen to the server (Mail, AnnotechERP
 * 40, step 3): flags with UID STORE; a move with UID MOVE, or COPY then
 * delete where the server has no MOVE; a delete from Deleted Items for good.
 * One SELECT per folder, each kind of action as one command over its UIDs.
 *
 * Done: the action goes (and a moved or deleted mail's row with it — sync
 * brings the moved copy in from its new folder). Failed: tried again on the
 * next run; after MAX_ATTEMPTS given up, and a move or delete undone here so
 * the mail shows again rather than vanishing.
 */
class ActionPusher
{
    public function __construct(private readonly MessageStore $store) {}

    /** @return int actions done */
    public function push(ImapConnection $imap, MailAccount $account): int
    {
        $actions = MailPendingAction::query()->where('mail_account_id', $account->id)->with('folder:id,path')->orderBy('created_at')->get();
        $done = 0;
        foreach ($actions->groupBy('mail_folder_id') as $folderActions) {
            $path = $folderActions->first()->folder?->path;
            if ($path === null) {
                MailPendingAction::query()->whereIn('id', $folderActions->pluck('id'))->delete();

                continue;
            }
            try {
                $imap->command('SELECT '.$imap->quote($path));
            } catch (Throwable $e) {
                $this->failed($folderActions, $e);

                continue;
            }
            foreach ($folderActions->groupBy(fn (MailPendingAction $a): string => $a->action.'|'.$a->target_path) as $group) {
                try {
                    $this->run($imap, $group);
                    $done += $group->count();
                } catch (ImapCommandFailed $e) {
                    $this->failed($group, $e);
                }
            }
            if ($folderActions->contains(fn (MailPendingAction $a): bool => in_array($a->action, ['MOVE', 'DELETE'], true)) && ! $imap->can('MOVE')) {
                try {
                    $imap->command('EXPUNGE'); // the COPY + \Deleted way of moving needs the deleted ones gone
                } catch (Throwable) {
                    // Next run expunges.
                }
            }
        }

        return $done;
    }

    /** @param Collection<int, MailPendingAction> $group one kind of action, one folder */
    private function run(ImapConnection $imap, Collection $group): void
    {
        /** @var MailPendingAction $first */
        $first = $group->first();
        $set = $group->pluck('uid')->unique()->sort()->implode(',');
        match ($first->action) {
            'SEEN' => $imap->command("UID STORE {$set} +FLAGS.SILENT (\\Seen)"),
            'UNSEEN' => $imap->command("UID STORE {$set} -FLAGS.SILENT (\\Seen)"),
            'FLAG' => $imap->command("UID STORE {$set} +FLAGS.SILENT (\\Flagged)"),
            'UNFLAG' => $imap->command("UID STORE {$set} -FLAGS.SILENT (\\Flagged)"),
            'ANSWER' => $imap->command("UID STORE {$set} +FLAGS.SILENT (\\Answered)"),
            'MOVE' => $this->move($imap, $set, (string) $first->target_path),
            'DELETE' => $this->delete($imap, $set),
            default => null,
        };

        $messageIds = $group->pluck('mail_message_id')->filter()->values();
        MailPendingAction::query()->whereIn('id', $group->pluck('id'))->delete();
        if (in_array($first->action, ['MOVE', 'DELETE'], true) && $messageIds->isNotEmpty()) {
            $this->store->forget(MailMessage::query()->whereIn('id', $messageIds)->get(['id', 'html_file']));
        }
    }

    private function move(ImapConnection $imap, string $set, string $target): void
    {
        if ($imap->can('MOVE')) {
            $imap->command("UID MOVE {$set} ".$imap->quote($target));

            return;
        }
        $imap->command("UID COPY {$set} ".$imap->quote($target));
        $imap->command("UID STORE {$set} +FLAGS.SILENT (\\Deleted)");
    }

    private function delete(ImapConnection $imap, string $set): void
    {
        $imap->command("UID STORE {$set} +FLAGS.SILENT (\\Deleted)");
        if ($imap->can('UIDPLUS')) {
            $imap->command("UID EXPUNGE {$set}");
        }
    }

    /** @param Collection<int, MailPendingAction> $group */
    private function failed(Collection $group, Throwable $e): void
    {
        foreach ($group as $action) {
            $attempts = $action->attempts + 1;
            if ($attempts >= MailPendingAction::MAX_ATTEMPTS) {
                if (in_array($action->action, ['MOVE', 'DELETE'], true) && $action->mail_message_id !== null) {
                    MailMessage::query()->whereKey($action->mail_message_id)->update(['hidden_at' => null]);
                }
                $action->delete();

                continue;
            }
            $action->forceFill(['attempts' => $attempts, 'last_error' => mb_substr($e->getMessage(), 0, 2000)])->save();
        }
    }
}
