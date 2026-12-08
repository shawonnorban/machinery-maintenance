<?php

declare(strict_types=1);

namespace App\Modules\Mail\Send;

use App\Modules\Mail\Models\MailAccount;
use RuntimeException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\MessageConverter;

/**
 * Laravel's `webmail` mail transport (Mail, AnnotechERP 40, step 6): the
 * ERP's own mail — the Order Summary day mail and anything else sent through
 * a Mail Service set to "Company mailbox" — leaves through that mailbox's
 * own SMTP server (SmtpSender: TLS, the approved certificate, the master
 * user) and its copy lands in the mailbox's Sent. The mail is always from
 * the mailbox's own address: the server would refuse any other.
 */
final class WebmailTransport extends AbstractTransport
{
    public function __construct(private readonly string $accountId)
    {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        $account = MailAccount::query()->with('host')->where('active', true)->find($this->accountId);
        if ($account === null || $account->host === null) {
            throw new RuntimeException('The mailbox this mail service sends through is gone or switched off.');
        }
        $email = MessageConverter::toEmail($message->getOriginalMessage());
        $name = $email->getFrom()[0]?->getName() ?: (string) $account->display_name;
        $email->from(new Address($account->email, $name));
        app(SmtpSender::class)->send($account, $email);
        SentCopy::append($account, $email->toString());
    }

    public function __toString(): string
    {
        return 'webmail://'.$this->accountId;
    }
}
