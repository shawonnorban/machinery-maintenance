<?php

declare(strict_types=1);

namespace App\Modules\Mail\Http\Controllers\Api;

use App\Modules\Mail\Models\MailSharedFile;
use App\Shared\Scopes\TenantScope;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A file sent as a link because it was too big for the mail server (Mail,
 * AnnotechERP 40, step 4). Its recipient has no login: the signed URL (the
 * `signed` middleware checks it and its 30-day end) is the key to this one
 * file. Always a download, never shown on our address; each one counted.
 */
class MailSharedApiController extends Controller
{
    public function show(string $id): StreamedResponse
    {
        $file = MailSharedFile::withoutGlobalScope(TenantScope::class)->find($id);
        abort_if($file === null || $file->expires_at->isPast() || ! Storage::disk('local')->exists($file->path), 410, 'This link has ended.');
        MailSharedFile::withoutGlobalScope(TenantScope::class)->whereKey($file->id)
            ->update(['downloads' => $file->downloads + 1, 'last_downloaded_at' => now()]);

        return Storage::disk('local')->download($file->path, $file->filename, [
            'Content-Type' => 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => 'sandbox',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
