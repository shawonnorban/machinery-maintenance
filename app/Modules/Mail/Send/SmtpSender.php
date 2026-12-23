<?php

declare(strict_types=1);

namespace App\Modules\Mail\Send;

use App\Modules\Mail\Models\MailAccount;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Sends one mail through the mailbox's own SMTP server (Mail, AnnotechERP 40,
 * step 4). `ssl` opens TLS at once (465), `starttls` upgrades and refuses
 * to go on without it (587), `none` stays plain (25, as Norban's Outlook
 * sends; the user, 2026-12-23) and logs in only if the server offers it. The certificate is checked
 * as usual, or — Norban's Dovecot/Postfix default — accepted only by its
 * approved SHA-256 fingerprint. It logs in the way the mailbox's IMAP does:
 * through the master user (Postfix asks Dovecot, which knows it) or the
 * mailbox's own password.
 */
class SmtpSender
{
    public function send(MailAccount $account, Email $email): void
    {
        $host = $account->host;
        $implicit = $host->smtp_encryption === 'ssl';
        $plain = $host->smtp_encryption === 'none';
        $transport = new EsmtpTransport($host->smtp_host, $host->smtp_port, $implicit);
        if ($plain) {
            $transport->setAutoTls(false); // "None", as Outlook has it (user, 2026-12-23): no STARTTLS even when offered
        } elseif (! $implicit) {
            $transport->setRequireTls(true);
        }
        $stream = $transport->getStream();
        if ($stream instanceof SocketStream) {
            $pin = $host->smtp_fingerprint;
            $stream->setTimeout(60);
            $stream->setStreamOptions(['ssl' => $pin !== null
                ? ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true, 'peer_fingerprint' => ['sha256' => $pin], 'SNI_enabled' => true, 'peer_name' => $host->smtp_host]
                : ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host->smtp_host, 'SNI_enabled' => true]]);
        }
        $login = $host->incomingFor($account); // the same login as IMAP: master user or the mailbox's own
        $transport->setUsername($login->username);
        $transport->setPassword($login->password);

        $recipients = array_merge($email->getTo(), $email->getCc(), $email->getBcc());
        $transport->send($email, new Envelope(new Address($account->email), $recipients));
    }
}
