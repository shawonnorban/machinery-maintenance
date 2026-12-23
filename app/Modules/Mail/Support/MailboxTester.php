<?php

declare(strict_types=1);

namespace App\Modules\Mail\Support;

use App\Modules\Mail\Models\MailAccount;
use Throwable;

/**
 * Logs in to one mailbox the way sync will (Mail, AnnotechERP 40, step 1):
 * through the master user, on the approved certificate. Keeps the answer on
 * the mailbox (status, error, Inbox count) and what the server offers after a
 * login on the server (IDLE, CONDSTORE …), which step 2's sync plan reads.
 */
class MailboxTester
{
    public function __construct(private readonly MailAdapters $adapters) {}

    /** @return array{status: string, error: ?string, capabilities: list<string>, folders: list<array{path: string, name: string, kind: string}>, inbox: ?array{messages: int, unseen: ?int}} */
    public function test(MailAccount $account): array
    {
        $host = $account->host;
        $result = ['status' => 'OK', 'error' => null, 'capabilities' => [], 'folders' => [], 'inbox' => null];
        $adapter = $this->adapters->for($host->isPop3() ? 'pop3' : 'imap');
        try {
            $adapter->connect($host->incomingFor($account));
            $result['capabilities'] = $adapter->capabilities();
            $folders = $adapter->folders();
            $result['folders'] = array_map(static fn (MailFolder $f): array => ['path' => $f->path, 'name' => $f->name, 'kind' => $f->kind], $folders);
            $inbox = collect($folders)->firstWhere('kind', 'inbox');
            if ($inbox !== null) {
                $status = $adapter->status($inbox->path);
                $result['inbox'] = ['messages' => $status->messages, 'unseen' => $status->unseen];
            }
        } catch (MailConnectionFailed $e) {
            $result['status'] = strtoupper($e->reason);
            $result['error'] = $e->getMessage();
        } catch (Throwable $e) {
            $result['status'] = 'UNREACHABLE';
            $result['error'] = $e->getMessage();
        } finally {
            $adapter->disconnect();
        }

        $account->forceFill([
            'status' => $result['status'], 'last_error' => $result['error'], 'tested_at' => now(),
            'inbox_messages' => $result['inbox']['messages'] ?? $account->inbox_messages,
        ])->save();
        if ($result['status'] === 'OK' && $result['capabilities'] !== []) {
            $host->forceFill(['imap_capabilities' => $result['capabilities']])->save();
        }

        return $result;
    }
}
