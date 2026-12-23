<?php

declare(strict_types=1);

namespace App\Modules\Mail\Jobs;

use App\Modules\Mail\Events\MailEvent;
use App\Modules\Mail\Models\MailMessage;
use App\Modules\Mail\Models\MailOutgoing;
use App\Modules\Mail\Models\MailPendingAction;
use App\Modules\Mail\Send\OutgoingComposer;
use App\Modules\Mail\Send\SentCopy;
use App\Modules\Mail\Send\SmtpSender;
use App\Shared\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Sends one mail, on the mail queue (Mail, AnnotechERP 40, step 4):
 * built, sent by SMTP, its copy put in the mailbox's Sent folder on the
 * server (so Outlook sees it too), and a reply's original marked \Answered.
 * A failed send is tried again after 1 and 5 minutes; the third failure
 * makes it FAILED with the reason, back in the person's Outbox to fix. The
 * person hears either way on their own channel.
 */
class SendMail implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public readonly string $outgoingId, public readonly string $companyId)
    {
        $this->onConnection(config('webmail.connection'));
        $this->onQueue(config('webmail.queue'));
    }

    public function handle(TenantContext $context, OutgoingComposer $composer, SmtpSender $sender): void
    {
        $context->forget();
        $context->set($this->companyId);
        $lock = Cache::lock('mail-send:'.$this->outgoingId, 660);
        if (! $lock->get()) {
            return;
        }
        try {
            $out = MailOutgoing::query()->find($this->outgoingId);
            if ($out === null || $out->status !== 'QUEUED') {
                return;
            }
            $out->forceFill(['status' => 'SENDING', 'attempts' => $out->attempts + 1])->save();
            $account = $out->account()->with('host')->firstOrFail();
            try {
                $email = $composer->build($out);
                $sender->send($account, $email);
            } catch (Throwable $e) {
                $this->failed2($out, $e);

                return;
            }
            $out->forceFill(['status' => 'SENT', 'sent_at' => now(), 'last_error' => null, 'next_attempt_at' => null])->save();
            $this->copyToSent($out, $email->toString());
            $this->markAnswered($out);
            $this->tell($out, 'sent');
        } finally {
            $lock->release();
        }
    }

    /** The server's Sent folder gets the copy, so the mailbox shows it everywhere; sync brings it here. */
    private function copyToSent(MailOutgoing $out, string $raw): void
    {
        $account = $out->account()->with('host')->first();
        if ($account !== null) {
            if (SentCopy::append($account, $raw)) {
                // Sent Items shows it now, not at the next run (POP3: the copy is already in, only the screen is told).
                $account->host?->isPop3() ? SyncMailbox::changed($account) : SyncMailbox::soon($account);
            }
        }
    }

    private function markAnswered(MailOutgoing $out): void
    {
        if (! in_array($out->mode, ['REPLY', 'REPLY_ALL'], true) || $out->source_message_id === null) {
            return;
        }
        $source = MailMessage::query()->find($out->source_message_id);
        if ($source === null || $source->is_answered) {
            return;
        }
        $source->forceFill(['is_answered' => true])->save();
        MailPendingAction::query()->create([
            'company_id' => $source->company_id, 'mail_account_id' => $source->mail_account_id, 'mail_folder_id' => $source->mail_folder_id,
            'mail_message_id' => $source->id, 'uid' => $source->uid, 'action' => 'ANSWER', 'user_id' => $out->user_id,
        ]);
        PushMailActions::dispatch($source->mail_account_id, $source->company_id);
    }

    /** Tried again after 1, then 5 minutes; the third failure stays, with its reason. */
    private function failed2(MailOutgoing $out, Throwable $e): void
    {
        $retry = MailOutgoing::RETRY;
        if ($out->attempts < count($retry)) {
            $wait = $retry[$out->attempts - 1];
            $out->forceFill(['status' => 'QUEUED', 'last_error' => mb_substr($e->getMessage(), 0, 2000), 'next_attempt_at' => now()->addMinutes($wait)])->save();
            self::dispatch($out->id, $out->company_id)->delay(now()->addMinutes($wait));

            return;
        }
        $out->forceFill(['status' => 'FAILED', 'last_error' => mb_substr($e->getMessage(), 0, 2000), 'next_attempt_at' => null])->save();
        $this->tell($out, 'failed');
    }

    private function tell(MailOutgoing $out, string $kind): void
    {
        try {
            event(new MailEvent($out->user_id, $kind, [
                'outgoing_id' => $out->id, 'subject' => $out->subject,
                'to' => collect($out->to ?? [])->map(fn (array $a): string => $a['name'] ?: $a['email'])->implode(', '),
                'error' => $kind === 'failed' ? $out->last_error : null,
            ]));
        } catch (Throwable) {
            // The Outbox shows it anyway.
        }
    }
}
