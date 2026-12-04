<?php

declare(strict_types=1);

namespace App\Shared\Files\Http\Controllers\Api;

use App\Shared\Files\Models\FileAttachment;
use App\Shared\Files\Support\Thumbnails;
use App\Shared\Http\Api\ApiController;
use App\Shared\Http\Api\ApiException;
use App\Shared\Http\Api\ApiResponse;
use App\Shared\Http\Api\ErrorCode;
use App\Shared\Scopes\TenantScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A file, once it already belongs to something (API 19.1).
 *
 * Uploading is done through the resource that owns the file — `POST
 * /assets/{asset}/documents`, `POST /work-orders/{workOrder}/attachments` —
 * because what a file may be attached to, and who may attach one, differs by
 * owner. Everything after that (reading metadata, downloading, deleting) is
 * the same operation regardless of what the file is evidence for, which is
 * what lives here.
 *
 * Two endpoints from the v1.0 spec are deliberately not built:
 *
 * `POST /files/presign` (a direct-to-storage upload URL) has nothing to
 * presign against — this deployment writes to local disk, not an
 * S3-compatible bucket, and a presigned URL for a filesystem that isn't
 * there would be a lie the client acts on.
 *
 * `GET/POST /files/{file}/versions` has no data model to serve — a
 * `FileAttachment` row has no previous-version column, and inventing one to
 * answer an endpoint nothing populates would be a version history that is
 * always empty. Both wait for the storage workstream ADR-066 deferred.
 */
class FileApiController extends ApiController
{
    public function show(FileAttachment $file): JsonResponse
    {
        $this->authorizeView($file);

        return ApiResponse::ok($file->toApiSummary());
    }

    /**
     * `302` to a short-lived signed URL (API 19.1), not the bytes directly.
     *
     * A bearer token proves who is asking; a signed URL proves what they were
     * allowed to fetch, for five minutes, without a token at all — the only
     * way to hand a photo to something that cannot send an Authorization
     * header, like a browser tab or an `<img>` tag.
     */
    public function download(FileAttachment $file): RedirectResponse
    {
        $this->authorizeView($file);
        $this->assertDownloadable($file);

        return redirect()->away(
            URL::temporarySignedRoute('api.v1.files.signed', now()->addMinutes(5), ['file' => $file->id]),
        );
    }

    /**
     * A picture's bytes straight back on the bearer's own request (2026-12-04):
     * the phone's order artwork never showed on the server, where `download()`'s
     * redirect to a signed address could point somewhere a phone cannot reach
     * (APP_URL, http behind https). `?size=thumb` gives the list's small copy
     * (Thumbnails), else the file itself, inline.
     */
    public function view(Request $request, FileAttachment $file): Response|StreamedResponse
    {
        $this->authorizeView($file);
        $this->assertDownloadable($file);
        if ($request->query('size') === 'thumb' && ($small = Thumbnails::small($file)) !== null) {
            return response($small[1], 200, ['Content-Type' => $small[0], 'Cache-Control' => 'private, max-age=86400', 'X-Content-Type-Options' => 'nosniff']);
        }
        abort_unless(Storage::disk($file->disk)->exists($file->path), 404);

        return Storage::disk($file->disk)->response($file->path, $file->original_name, [
            'Content-Type' => $file->mime_type,
            'Content-Disposition' => sprintf('inline; filename="%s"', $file->original_name),
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * The actual bytes, reached only through a signature `download()` minted
     * moments earlier. No bearer token and no permission check here — the
     * signature already proves a caller who passed both was handed this exact
     * file id, and there is no caller identity on this request to check a
     * permission against even if one were wanted.
     */
    public function signed(string $file): StreamedResponse
    {
        $attachment = FileAttachment::withoutGlobalScope(TenantScope::class)->findOrFail($file);

        $this->assertDownloadable($attachment);

        abort_unless(Storage::disk($attachment->disk)->exists($attachment->path), 404);

        return Storage::disk($attachment->disk)->response(
            $attachment->path,
            $attachment->original_name,
            [
                'Content-Type' => $attachment->mime_type,
                'Content-Disposition' => sprintf(
                    '%s; filename="%s"',
                    $attachment->isImage() ? 'inline' : 'attachment',
                    $attachment->original_name,
                ),
                'Cache-Control' => 'private, max-age=0, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }

    public function destroy(FileAttachment $file): JsonResponse
    {
        $this->authorizeView($file);
        $this->authorizeManage($file);

        // A checklist result that still names this file is a completed
        // safety record with evidence attached to it. Nothing else in this
        // schema keeps a foreign key to a file, so this is the one reference
        // worth refusing over rather than a general-purpose lookup.
        if ($file->attachable_type === 'work_order'
            && DB::table('work_order_checklist_results')->where('file_id', $file->id)->exists()) {
            throw ApiException::of(ErrorCode::DEPENDENT_RECORDS_EXIST, __('file.referenced_by_checklist'));
        }

        Storage::disk($file->disk)->delete($file->path);
        $file->delete();

        return ApiResponse::noContent();
    }

    private function assertDownloadable(FileAttachment $file): void
    {
        if (! $file->isDownloadable()) {
            // 409, not 404 (API 19.1 rule 3): the file exists and the caller
            // may see it, it simply is not usable yet.
            throw ApiException::of(
                ErrorCode::FILE_SCAN_PENDING,
                $file->scan_status === 'INFECTED' ? __('file.infected') : __('file.scan_pending'),
            );
        }
    }

    /**
     * Which permission answers for a file depends on what it is attached to
     * (FileAttachmentController mirrors this for the web download route): a
     * machine's manual is not evidence from somebody's work order, and asking
     * for the work order permission to read one would deny it to the people
     * who need it.
     */
    private function authorizeView(FileAttachment $file): void
    {
        // A ticket carries no permission of its own (Platform API §7 — not
        // an administrative act) — whoever can already reach the ticket
        // (tenant scope, or platform.auth) may see its files, same as they
        // may already read the ticket itself.
        if ($file->attachable_type === 'support_ticket') {
            return;
        }

        $this->allow(match ($file->attachable_type) {
            'asset' => 'asset.asset.view',
            'breakdown' => 'breakdown.breakdown.view',
            'fabric_roll', 'fabric_inspection' => 'itemmaster.roll.view_any',
            'company_document' => 'settings.company.manage',
            'fin_machine_key_image' => 'finishing.master.view',
            'ws_spec_ob_file' => 'workstudy.spec.view',
            'merch_style_item_image', 'merch_style_attachment' => 'merchandise.style.view',
            'merch_print_artwork' => 'merchandise.sample.view',
            'proto_document' => 'prototype.sample360.view',
            'ss_handover' => 'salesshipment.shipment.view',
            'ss_export_doc', 'ss_certificate', 'ss_attachment' => 'salesshipment.exportdoc.view',
            'tx_export_bill', 'tx_export_lc_prc' => 'tradeexport.export.view',
            'tx_bill_of_entry' => 'tradeexport.import.view',
            'sm_grn' => 'storematerial.view',
            'hr_employee_photo' => 'hrpayroll.employee.view',
            'hr_rejoin_doc' => 'hrpayroll.movement.view',
            'bg_shared_document' => 'buyergateway.visibility.view',
            'bg_portal_logo' => 'buyergateway.admin.view',
            'ai_intake_file' => 'aiimport.intake.view',
            'ds_sample_image' => 'devsample.view',
            'os_artwork' => 'ordersummary.view',
            'os_document' => 'ordersummary.view',
            'pb_artwork' => 'prebudget.view',
            'tms_odometer_photo' => 'transport.view',
            default => 'work_order.work_order.view',
        });
    }

    private function authorizeManage(FileAttachment $file): void
    {
        if ($file->attachable_type === 'support_ticket') {
            // `request()->user()` rather than `$this->caller()`: this
            // branch is reached from both the tenant and the platform side,
            // and `ApiCaller` only ever knows how to resolve a tenant
            // token — a platform request's Sanctum token authenticates
            // through a wholly different guard (`AuthenticatePlatformToken`),
            // which `request()->user()` reads correctly either way since
            // both middlewares set the same user resolver.
            $user = request()->user();
            $isUploader = $user !== null && $file->uploaded_by === $user->id;
            $isPlatformStaff = $user !== null && $user->is_platform_admin;

            if (! $isUploader && ! $isPlatformStaff) {
                throw ApiException::of(ErrorCode::FORBIDDEN);
            }

            return;
        }

        $this->allow(match ($file->attachable_type) {
            'asset' => 'asset.document.manage',
            'breakdown' => 'breakdown.breakdown.repair',
            'fabric_roll', 'fabric_inspection' => 'itemmaster.roll.inspect',
            'company_document' => 'settings.company.manage',
            'fin_machine_key_image' => 'finishing.master.manage',
            'ws_spec_ob_file' => 'workstudy.spec.manage',
            'merch_style_item_image', 'merch_style_attachment' => 'merchandise.style.manage',
            'merch_print_artwork' => 'merchandise.sample.manage',
            'proto_document' => 'prototype.sample360.manage',
            'ss_handover' => 'salesshipment.shipment.manage',
            'ss_export_doc', 'ss_certificate', 'ss_attachment' => 'salesshipment.exportdoc.manage',
            'tx_export_bill', 'tx_export_lc_prc' => 'tradeexport.export.manage',
            'tx_bill_of_entry' => 'tradeexport.import.manage',
            'sm_grn' => 'storematerial.receive',
            'hr_employee_photo' => 'hrpayroll.employee.manage',
            'hr_rejoin_doc' => 'hrpayroll.movement.manage',
            'bg_shared_document' => 'buyergateway.visibility.manage',
            'bg_portal_logo' => 'buyergateway.admin.manage',
            'ai_intake_file' => 'aiimport.intake.manage',
            'ds_sample_image' => 'devsample.update',
            'os_artwork' => 'ordersummary.update',
            'os_document' => 'ordersummary.document.delete', // an order's Document file: an admin's to remove
            'pb_artwork' => 'prebudget.update',
            'tms_odometer_photo' => 'transport.manage',
            default => 'work_order.work_order.update',
        });
    }
}
