<?php

declare(strict_types=1);

namespace App\Modules\Mail\Http\Controllers\Api;

use App\Modules\Audit\Services\AuditRecorder;
use App\Modules\Mail\Support\MailStorage;
use App\Modules\Tenancy\Models\Company;
use App\Shared\Http\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * The platform's side of Mail (AnnotechERP 40): how much attachment space a
 * customer may keep, beside the module switch (Platform → tenant → Modules).
 */
class MailPlatformApiController extends Controller
{
    public function __construct(private readonly AuditRecorder $audit) {}

    public function show(Company $company): JsonResponse
    {
        return ApiResponse::ok(MailStorage::of($company->id));
    }

    public function update(Request $request, Company $company): JsonResponse
    {
        $data = $request->validate(['limit_gb' => ['present', 'nullable', 'numeric', 'min:0.1', 'max:10000']]);
        $mb = $data['limit_gb'] === null ? null : (int) round((float) $data['limit_gb'] * 1024);
        MailStorage::setLimit($company->id, $mb, $request->user()?->id);
        $this->audit->event('SUBSCRIPTION_CHANGED', ['reason' => 'MAIL_STORAGE_LIMIT', 'company_id' => $company->id, 'limit_mb' => $mb],
            userId: $request->user()?->id, label: $mb === null ? 'Mail storage: no limit' : 'Mail storage: '.$data['limit_gb'].' GB');

        return ApiResponse::ok(MailStorage::of($company->id));
    }
}
