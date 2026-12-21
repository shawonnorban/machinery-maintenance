<?php

declare(strict_types=1);

namespace Tests\Feature\Mail;

use App\Modules\Api\Actions\IssueApiToken;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\PermissionResolver;
use App\Modules\Identity\Support\MenuRegistry;
use App\Modules\Identity\Support\RoleBlueprint;
use App\Modules\Mail\Models\MailAccount;
use App\Modules\Mail\Models\MailHost;
use App\Modules\Platform\Support\LicensedModules;
use App\Modules\Tenancy\Models\Company;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TenantFixture;
use Tests\TestCase;

/**
 * Mail step 0 (AnnotechERP 40, plan 40/01 §7): the module is sold separately
 * — off until the platform switches it on, then in the sidebar with its mail
 * screen — and its permissions: only an admin sets mail accounts up, and a
 * person's own active account is what opens Mail to them, whatever their role
 * (user, 2026-12-20).
 */
class MailModuleTest extends TestCase
{
    use RefreshDatabase;

    private Company $delta;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        LicensedModules::forget();
        $this->delta = TenantFixture::company('Delta Apparels Ltd', 'DAL');
        TenantFixture::factory($this->delta, 'Norban Comtex Ltd', 'NCL');
        TenantFixture::actingAsTenant($this->delta);
        $this->owner = TenantFixture::user($this->delta, 'COMPANY_OWNER', 'owner@delta.test');
    }

    public function test_the_module_is_off_until_the_platform_switches_it_on(): void
    {
        $this->assertContains('MAIL', LicensedModules::OPT_IN);
        $this->assertNotContains('MAIL', $this->moduleCodes());
        $this->assertFalse(LicensedModules::permits($this->delta->id, 'mail.use'));
        $this->assertContains('/mail', LicensedModules::lockedUrls($this->delta->id));

        $this->enable();

        $this->assertContains('MAIL', $this->moduleCodes());
        $this->assertTrue(LicensedModules::permits($this->delta->id, 'mail.use'));
        $this->assertNotContains('/mail', LicensedModules::lockedUrls($this->delta->id));
        $catalog = LicensedModules::catalog();
        $this->assertFalse($catalog['MAIL']['default']);
        $this->assertNotNull($catalog['MAIL']['description']);
    }

    public function test_the_mail_screen_sits_in_the_overview_and_opens_with_mail_use(): void
    {
        $screen = collect(MenuRegistry::menus())->firstWhere(0, 'MAIL.INBOX');
        $this->assertSame(['MAIL.INBOX', 'MAIL', null, 'mail.screens.inbox', '/mail', 'Inbox', ['mail.use'], ['mail'], true], $screen);
        $this->assertSame('OVERVIEW', MenuRegistry::sectionOf('MAIL'));
        $this->assertSame(['mail.use'], MenuRegistry::gates()['MAIL.INBOX']);
    }

    public function test_a_mail_account_opens_the_module_and_no_role_does(): void
    {
        $this->enable();
        $this->assertTrue(RoleBlueprint::adminOnly('mail.accounts.manage'));

        // The admin sets accounts up, and has no mail screen without an account either.
        $admin = TenantFixture::user($this->delta, 'FACTORY_ADMIN', 'admin@delta.test');
        $this->assertTrue($admin->can('mail.accounts.manage'));
        $this->assertTrue($admin->can('mail.monitor'));
        $this->assertFalse($admin->can('mail.use'));

        foreach (['FACTORY_MANAGER', 'MERCHANDISING_HEAD', 'EMPLOYEE'] as $n => $code) {
            $user = TenantFixture::user($this->delta, $code, strtolower($code).'@delta.test');
            TenantFixture::actingAsTenant($this->delta);
            $this->assertFalse($user->can('mail.use'), "{$code} has no account yet");
            $this->assertFalse($user->can('mail.accounts.manage'), "{$code} does not set accounts up");
            $this->assertNotContains('MAIL', $this->moduleCodes($user));

            // Setting the account is enough, whatever the role.
            $account = $this->account("person{$n}@delta.test", $user);
            $this->assertTrue($this->fresh($user)->can('mail.use'), "{$code} opens Mail");
            $this->assertContains('MAIL', $this->moduleCodes($user));

            // Switched off, it is gone again.
            $account->forceFill(['active' => false])->save();
            $this->assertFalse($this->fresh($user)->can('mail.use'));
            $this->assertNotContains('MAIL', $this->moduleCodes($user));
        }

        // While the platform has not given the company the module, an account opens nothing.
        $user = TenantFixture::user($this->delta, 'HR_EXECUTIVE', 'hr@delta.test');
        $this->account('hr-mail@delta.test', $user);
        DB::table('company_modules')->where('company_id', $this->delta->id)->where('module_code', 'MAIL')->update(['enabled' => false]);
        LicensedModules::forget();
        $this->assertFalse($this->fresh($user)->can('mail.use'));
    }

    private function account(string $email, User $user): MailAccount
    {
        TenantFixture::actingAsTenant($this->delta);
        $host = MailHost::query()->firstOrCreate(['company_id' => $this->delta->id, 'name' => 'T'], ['imap_host' => '127.0.0.1', 'imap_port' => 1, 'smtp_host' => '127.0.0.1', 'smtp_port' => 1]);

        return MailAccount::query()->create(['company_id' => $this->delta->id, 'user_id' => $user->id, 'mail_host_id' => $host->id, 'email' => $email, 'login' => $email]);
    }

    /** The person as their next request finds them (permissions are worked out once a request). */
    private function fresh(User $user): User
    {
        app(PermissionResolver::class)->flush();

        return $user->fresh();
    }

    private function enable(): void
    {
        DB::table('company_modules')->insert(['id' => (string) Str::ulid(), 'company_id' => $this->delta->id, 'module_code' => 'MAIL', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        LicensedModules::forget();
    }

    /** @return list<string> */
    private function moduleCodes(?User $user = null): array
    {
        app(PermissionResolver::class)->flush();
        $this->flushHeaders();
        $token = app(IssueApiToken::class)->forUser($user ?? $this->owner, $this->delta->id, 'Test token')['plain'];

        return array_column($this->withToken($token)->getJson('/api/v1/access/navigation')->assertOk()->json('data'), 'code');
    }
}
