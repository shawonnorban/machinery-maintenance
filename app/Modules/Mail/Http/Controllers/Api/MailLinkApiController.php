<?php

declare(strict_types=1);

namespace App\Modules\Mail\Http\Controllers\Api;

use App\Modules\Mail\Models\MailLink;
use App\Modules\Mail\Support\MailAccess;
use App\Modules\Mail\Support\MailRecords;
use App\Modules\Mail\Support\MailToIntake;
use App\Shared\Http\Api\ApiController;
use App\Shared\Http\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The mail and the rest of the ERP (Mail, AnnotechERP 40, step 6): joining a
 * mail to a record — an Order Summary job, a Pre-Budget, a requisition, a
 * dev sample, an export statement, a buyer — finding those records, taking a
 * link away, and sending a mail to AI File & PO Import. A mail is reached
 * only through a mailbox given to the caller; a record only through its own
 * permission and row scope.
 */
class MailLinkApiController extends ApiController
{
    /** The records a mail can be joined to, by text: the picker. */
    public function records(Request $request): JsonResponse
    {
        $this->allow('mail.use');
        $data = $request->validate(['type' => ['nullable', 'string', 'max:12'], 'q' => ['nullable', 'string', 'max:100']]);
        $types = MailRecords::allowed($this->caller());
        $type = $data['type'] ?? 'all';

        return ApiResponse::ok(['types' => $types, 'type' => $type, 'results' => $type === 'all' || in_array($type, $types, true) ? MailRecords::search($this->caller(), $type, (string) ($data['q'] ?? '')) : []]);
    }

    public function store(Request $request, string $id): JsonResponse
    {
        $this->allow('mail.use');
        $m = MailAccess::message($this->me(), $id);
        $data = $request->validate(['type' => ['required', 'string', 'max:12'], 'ref' => ['required', 'string', 'max:64']]);
        if ($data['type'] === 'ai' || ! MailRecords::exists($this->caller(), $data['type'], $data['ref'])) {
            throw ValidationException::withMessages(['ref' => __('mail.links.not_found')]);
        }
        MailLink::query()->firstOrCreate(
            ['mail_account_id' => $m->mail_account_id, 'message_key' => MailLink::keyOf($m), 'type' => $data['type'], 'ref' => $data['ref']],
            ['company_id' => $m->company_id, 'created_by' => $this->me()],
        );

        return ApiResponse::ok(['links' => MailRecords::linksOf($this->caller(), $m)]);
    }

    public function destroy(string $id, string $link): JsonResponse
    {
        $this->allow('mail.use');
        $m = MailAccess::message($this->me(), $id);
        MailLink::query()->whereKey($link)->where('mail_account_id', $m->mail_account_id)->where('message_key', MailLink::keyOf($m))
            ->where('type', '!=', 'ai')->delete();

        return ApiResponse::ok(['links' => MailRecords::linksOf($this->caller(), $m)]);
    }

    /** "AI Import": the whole mail into AI File & PO Import's intake. */
    public function aiImport(string $id, MailToIntake $intake): JsonResponse
    {
        $this->allow('mail.use');
        $this->allow('aiimport.intake.manage');
        $m = MailAccess::message($this->me(), $id);
        $out = $intake->send($m, (string) $this->caller()->companyId, $this->me());

        return ApiResponse::ok([...$out, 'links' => MailRecords::linksOf($this->caller(), $m)]);
    }

    private function me(): string
    {
        return (string) $this->caller()->auditUserId();
    }
}
