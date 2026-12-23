<?php

declare(strict_types=1);

namespace App\Modules\Mail\Models;

use App\Modules\Mail\Support\MailServer;
use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The company's mail server (Mail, AnnotechERP 40, step 1): its incoming
 * (IMAP or POP3) and SMTP ends, the Dovecot master user that opens every mailbox, and the
 * certificates an admin approved. Shown on screen as "Mail Server".
 */
class MailHost extends BaseModel
{
    use BelongsToTenant;

    public const AUTH_MODES = ['MASTER', 'MAILBOX'];

    protected $table = 'mail_hosts';

    protected $fillable = [
        'company_id', 'name', 'imap_host', 'imap_port', 'imap_encryption', 'smtp_host', 'smtp_port', 'smtp_encryption',
        'auth_mode', 'master_user', 'master_password', 'master_separator', 'imap_fingerprint', 'smtp_fingerprint',
        'imap_certificate', 'smtp_certificate', 'imap_capabilities', 'smtp_capabilities', 'smtp_size_limit',
        'probed_at', 'trusted_at', 'trusted_by', 'active', 'remarks', 'created_by', 'footer_enabled', 'footer_text', 'link_over_mb', 'keep_mode', 'incoming_protocol',
    ];

    /** Outlook's "Account Type" (user, 2026-12-23): the imap_* columns hold the incoming end either way. */
    public const PROTOCOLS = ['pop3', 'imap'];

    /** POP3: only the Inbox is on the server; folders, read marks and deletes stay here. */
    public function isPop3(): bool
    {
        return $this->incoming_protocol === 'pop3';
    }

    /** LIST: the ERP server keeps only the mail list; text and files come from the mail server when opened and stay on the person's PC (user, 2026-12-21). ALL: kept here too. */
    public const KEEP_MODES = ['LIST', 'ALL'];

    public function keepsList(): bool
    {
        return $this->keep_mode !== 'ALL';
    }

    protected $hidden = ['master_password'];

    protected function casts(): array
    {
        return [
            'imap_port' => 'integer', 'smtp_port' => 'integer', 'master_password' => 'encrypted',
            'imap_certificate' => 'array', 'smtp_certificate' => 'array', 'imap_capabilities' => 'array', 'smtp_capabilities' => 'array',
            'smtp_size_limit' => 'integer', 'probed_at' => 'datetime', 'trusted_at' => 'datetime', 'active' => 'boolean', 'footer_enabled' => 'boolean', 'link_over_mb' => 'integer',
        ];
    }

    /** @return HasMany<MailAccount, $this> */
    public function accounts(): HasMany
    {
        return $this->hasMany(MailAccount::class, 'mail_host_id');
    }

    /**
     * How to log in to one mailbox on this server. Master user: Dovecot's
     * "<mailbox login><separator><master user>" with the master password.
     */
    public function incomingFor(MailAccount $account): MailServer
    {
        $master = $this->auth_mode === 'MASTER';

        return new MailServer(
            $this->isPop3() ? 'pop3' : 'imap', $this->imap_host, $this->imap_port, $this->imap_encryption,
            $master ? $account->login.$this->master_separator.$this->master_user : $account->login,
            (string) ($master ? $this->master_password : $account->password),
            $this->imap_fingerprint,
        );
    }
}
