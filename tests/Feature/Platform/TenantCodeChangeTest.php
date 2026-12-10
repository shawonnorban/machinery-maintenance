<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Models\Company;
use App\Shared\Scopes\TenantScope;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\PlatformFixture;
use Tests\Support\TenantFixture;
use Tests\TestCase;

/**
 * The customer code changes from the platform (user, 2026-11-29: the demo's
 * "DAL" had to become the company's own): the current code typed back and a
 * reason; a code any other company holds — a closed one too — is refused;
 * from then on phones sign in with the new code, not the old.
 */
class TenantCodeChangeTest extends TestCase
{
    use RefreshDatabase;

    private Company $delta;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        $this->delta = TenantFixture::company('Delta Apparels Ltd', 'DAL');
        TenantFixture::actingAsTenant($this->delta);
        TenantFixture::user($this->delta, 'COMPANY_OWNER', 'owner@delta.test');
        $this->staff = PlatformFixture::staff();
    }

    public function test_the_platform_changes_a_company_code_and_phones_sign_in_with_the_new_one(): void
    {
        $this->login('dal')->assertCreated();

        // The current code must be typed back, a reason given, and the new one be free.
        $this->change(['code' => 'NGL', 'confirm_code' => 'XYZ'])->assertUnprocessable()->assertJsonValidationErrors('confirm_code');
        $this->change(['code' => 'NGL', 'reason' => 'short'])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->change(['code' => 'dal'])->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->change(['code' => 'NG L'])->assertUnprocessable()->assertJsonValidationErrors('code');
        $other = TenantFixture::company('Omega Textiles Ltd', 'OTL');
        $this->change(['code' => 'otl'])->assertUnprocessable()->assertJsonValidationErrors('code');
        $other->delete();
        $this->change(['code' => 'OTL'])->assertUnprocessable()->assertJsonValidationErrors('code');

        // Typed in any case, kept in capitals.
        $this->change(['code' => 'ngl', 'confirm_code' => 'dal'])->assertOk()->assertJsonPath('data.code', 'NGL');
        $this->assertSame('NGL', $this->delta->fresh()->code);
        $logged = AuditLog::withoutGlobalScope(TenantScope::class)->latest('created_at')->limit(5)->get(['action', 'entity_label']);
        $this->assertSame(1, AuditLog::withoutGlobalScope(TenantScope::class)->where('entity_label', 'TENANT_CODE_CHANGED')->count(), $logged->toJson());

        $this->login('NGL')->assertCreated();
        $this->login('DAL')->assertUnprocessable()->assertJsonValidationErrors('company_code');
    }

    /** @param array<string, string> $data */
    private function change(array $data): \Illuminate\Testing\TestResponse
    {
        $this->flushHeaders();

        return $this->withToken(PlatformFixture::token($this->staff))
            ->postJson('/api/v1/platform/tenants/'.$this->delta->id.'/code', $data + ['confirm_code' => 'DAL', 'reason' => 'The demo code becomes the company own code.']);
    }

    private function login(string $code): \Illuminate\Testing\TestResponse
    {
        $this->flushHeaders();

        return $this->postJson('/api/v1/auth/login', ['email' => 'owner@delta.test', 'password' => 'correct-horse-battery', 'company_code' => $code]);
    }
}
