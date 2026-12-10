<?php

declare(strict_types=1);

namespace App\Modules\Mail\Providers;

use App\Modules\Mail\Send\WebmailTransport;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\ServiceProvider;

/**
 * Mail (AnnotechERP 40). Step 6: the `webmail` transport — a mailer set as
 * ['transport' => 'webmail', 'account' => <mail account id>] sends through
 * that company mailbox and keeps the copy in its Sent.
 */
class MailServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Mail::extend('webmail', fn (array $config) => new WebmailTransport((string) ($config['account'] ?? '')));
    }
}
