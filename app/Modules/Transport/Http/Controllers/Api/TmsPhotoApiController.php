<?php

declare(strict_types=1);

namespace App\Modules\Transport\Http\Controllers\Api;

use App\Shared\Files\Actions\StoreFileAttachment;
use App\Shared\Http\Api\ApiController;
use App\Shared\Http\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * An odometer photo (user, 2026-12-02: mandatory at the start and end of an
 * office vehicle's trip and of a rental vehicle's day). Stored first; the id
 * is then sent with the start or end.
 */
class TmsPhotoApiController extends ApiController
{
    public const TYPE = 'tms_odometer_photo';

    public function __invoke(Request $request, StoreFileAttachment $files): JsonResponse
    {
        $this->allowEither('transport.manage', 'transport.trip');
        $request->validate(['file' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,heic', 'max:8192']]);
        $file = $files->handle($request->file('file'), self::TYPE, $this->caller()->companyId, $this->caller()->auditUserId());

        return ApiResponse::created(['id' => $file->id, 'url' => "/api/files/{$file->id}/download"]);
    }
}
