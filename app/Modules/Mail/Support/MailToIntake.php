<?php

declare(strict_types=1);

namespace App\Modules\Mail\Support;

use App\Modules\AiCore\Services\AiGateway;
use App\Modules\AiCore\Services\DocumentParts;
use App\Modules\AiImport\Http\Controllers\Api\AiImportApiController;
use App\Modules\AiImport\Jobs\ReadIntakeFile;
use App\Modules\AiImport\Models\IntakeFile;
use App\Modules\AiImport\Support\ImportBook;
use App\Modules\Mail\Imap\ImapConnection;
use App\Modules\Mail\Models\MailAccount;
use App\Modules\Mail\Models\MailboxFolder;
use App\Modules\Mail\Models\MailLink;
use App\Modules\Mail\Models\MailMessage;
use App\Modules\Mail\Sync\MessageStore;
use App\Shared\Files\Actions\StoreFileAttachment;
use App\Shared\Http\Api\ApiException;
use App\Shared\Http\Api\ErrorCode;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * "AI Import" on a mail (Mail, AnnotechERP 40, step 6): the whole mail as
 * the server holds it — headers, body and every attachment, an .eml — goes
 * into AI File & PO Import's intake the way an upload does (a file in
 * `ai_intake_file`, a row arrived by EMAIL), and is read at once when
 * reading runs by itself. The buyer comes from what the mail is joined to.
 * One mail goes in once: a second click shows the row it already made.
 */
final class MailToIntake
{
    public function __construct(private readonly StoreFileAttachment $files, private readonly AiGateway $gateway) {}

    /** @return array{id: string, created: bool, stage: string} */
    public function send(MailMessage $m, string $companyId, ?string $userId): array
    {
        $key = MailLink::keyOf($m);
        $done = MailLink::query()->where('mail_account_id', $m->mail_account_id)->where('message_key', $key)->where('type', 'ai')->value('ref');
        if ($done !== null && ($row = IntakeFile::query()->find($done)) !== null) {
            return ['id' => $row->id, 'created' => false, 'stage' => (string) $row->stage];
        }
        if ((int) $m->size > AiImportApiController::MAX_BYTES) {
            throw ValidationException::withMessages(['message' => __('mail.links.too_big', ['mb' => intdiv(AiImportApiController::MAX_BYTES, 1048576)])]);
        }

        $raw = $this->raw($m);
        try {
            $name = trim(preg_replace('/[^\pL\pN _.,()&-]+/u', ' ', (string) $m->subject) ?? '') ?: 'mail';
            $upload = new UploadedFile($raw, mb_substr($name, 0, 120).'.eml', 'message/rfc822', null, true);
            $file = $this->files->handle($upload, 'ai_intake_file', $companyId, $userId, [...DocumentParts::readableTypes(), 'text/plain'], AiImportApiController::MAX_BYTES);
        } finally {
            @unlink($raw);
        }

        $row = IntakeFile::query()->create([
            'company_id' => $companyId, 'file' => "/api/files/{$file->id}/download", 'arrived_by' => 'EMAIL', 'stage' => 'QUEUED', 'confidence' => 0,
            'buyer_id' => MailRecords::buyerFor($m), 'size_mb' => ImportBook::sizeMb((int) $file->size_bytes),
            'received_on' => CarbonImmutable::parse($m->received_at ?? now())->setTimezone('Asia/Dhaka')->toDateString(),
        ]);
        MailLink::query()->create(['company_id' => $companyId, 'mail_account_id' => $m->mail_account_id, 'message_key' => $key, 'type' => 'ai', 'ref' => $row->id, 'created_by' => $userId]);
        if ($this->gateway->autoRuns('FILE_READING')) {
            ReadIntakeFile::dispatch($row->id, $companyId, app()->getLocale(), $userId);
        }

        return ['id' => $row->id, 'created' => true, 'stage' => (string) $row->stage];
    }

    /** The mail from the server to a temporary file, streamed (never whole in memory). */
    private function raw(MailMessage $m): string
    {
        $account = MailAccount::query()->with('host')->findOrFail($m->mail_account_id);
        $folder = MailboxFolder::query()->findOrFail($m->mail_folder_id);
        $path = (string) tempnam(sys_get_temp_dir(), 'maileml');
        $out = fopen($path, 'wb');
        $imap = new ImapConnection;
        try {
            $imap->open($account->host->incomingFor($account));
            $imap->command('EXAMINE '.$imap->quote($folder->path));
            $rows = $imap->commandToSink('UID FETCH '.(int) $m->uid.' (UID BODY.PEEK[])', static function (string $chunk) use ($out): void {
                fwrite($out, $chunk);
            });
            foreach ($rows as $values) {
                $value = MessageStore::fetchData($values)['BODY[]'] ?? null;
                if (is_string($value)) {
                    fwrite($out, $value); // small: it came in the answer itself
                }
            }
        } catch (Throwable) {
            fclose($out);
            @unlink($path);
            throw ApiException::of(ErrorCode::DEPENDENCY_UNAVAILABLE, __('mail.links.server_failed'));
        } finally {
            $imap->close();
        }
        fclose($out);
        if ((int) filesize($path) === 0) {
            @unlink($path);
            throw ApiException::of(ErrorCode::DEPENDENCY_UNAVAILABLE, __('mail.links.server_failed'));
        }

        return $path;
    }
}
