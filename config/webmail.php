<?php

declare(strict_types=1);

/*
 * Mail module (AnnotechERP 40) — how mailbox sync runs. Named `webmail` so it
 * never mixes with Laravel's own `mail` (the mailer that sends notices).
 */
return [
    // Horizon's mail supervisor works this queue alone, so 300+ mailboxes never hold up other jobs.
    'queue' => env('WEBMAIL_QUEUE', 'mail'),
    'connection' => env('WEBMAIL_QUEUE_CONNECTION', 'redis-mail'),

    // Minutes between two syncs of a mailbox: someone has it open on the mail
    // screen (the last 30 minutes) → often; nobody → now and then. Without the
    // server's push notice these are the only way new mail arrives.
    'interval_open' => (int) env('WEBMAIL_INTERVAL_OPEN', 1),
    'interval_idle' => (int) env('WEBMAIL_INTERVAL_IDLE', 10),

    // Older mail (the history window, 12 months unless the mailbox says
    // otherwise) comes in only at night by default, slowly, newest first —
    // "night" (22:00–06:00 Dhaka) or "always".
    'backfill' => env('WEBMAIL_BACKFILL', 'night'),

    // How much one run does per folder.
    'first_batch' => (int) env('WEBMAIL_FIRST_BATCH', 200),
    'forward_batch' => (int) env('WEBMAIL_FORWARD_BATCH', 500),
    'backfill_batch' => (int) env('WEBMAIL_BACKFILL_BATCH', 200),
    'fetch_chunk' => 50,

    // The text a mail shows is fetched up to this many bytes per part.
    'body_limit' => 2 * 1024 * 1024,

    // Flags and removals are checked on this many newest mails every run, and on all of a folder hourly.
    'flag_window' => 500,

    // Seconds one run may spend before it stops the backfill and the downloads for the next run.
    'run_budget' => (int) env('WEBMAIL_RUN_BUDGET', 240),

    // Attachments kept on our disk this long, then they open from the mail server again (user, 2026-12-05).
    'attachment_days' => (int) env('WEBMAIL_ATTACHMENT_DAYS', 90),
];
