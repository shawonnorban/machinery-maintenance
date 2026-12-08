<?php

declare(strict_types=1);

namespace Tests\Feature\Mail;

use App\Modules\Api\Actions\IssueApiToken;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\MenuRegistry;
use App\Modules\Identity\Support\RoleBlueprint;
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
 * screen — and its permissions: every desk role may open Mail (what it shows
 * is the mailboxes given to one, step 1), only an admin sets mailboxes up,
 * and no supplier, driver, plain employee or platform role gets it.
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

    public function test_desk_roles_open_mail_and_only_an_admin_sets_mailboxes_up(): void
    {
        $this->enable();
        $this->assertTrue(RoleBlueprint::adminOnly('mail.accounts.manage'));

        $admin = TenantFixture::user($this->delta, 'FACTORY_ADMIN', 'admin@delta.test');
        $this->assertTrue($admin->can('mail.use'));
        $this->assertTrue($admin->can('mail.accounts.manage'));
        $this->assertTrue($admin->can('mail.monitor'));

        foreach (['FACTORY_MANAGER', 'HR_EXECUTIVE', 'MERCHANDISING_HEAD', 'COMMERCIAL_EXECUTIVE'] as $code) {
            $user = TenantFixture::user($this->delta, $code, strtolower($code).'@delta.test');
            $this->assertTrue($user->can('mail.use'), "{$code} opens Mail");
            $this->assertFalse($user->can('mail.accounts.manage'), "{$code} does not set mailboxes up");
        }

        foreach (['DRIVER', 'SUPPLIER', 'EMPLOYEE'] as $code) {
            $user = TenantFixture::user($this->delta, $code, strtolower($code).'@delta.test');
            $this->assertFalse($user->can('mail.use'), "{$code} has no Mail");
        }
        $this->assertSame(0, \App\Modules\Identity\Models\Role::where('name', 'PLATFORM_SUPER_ADMIN')->firstOrFail()->permissions->count());
    }

    private function enable(): void
    {
        DB::table('company_modules')->insert(['id' => (string) Str::ulid(), 'company_id' => $this->delta->id, 'module_code' => 'MAIL', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        LicensedModules::forget();
    }

    /** @return list<string> */
    private function moduleCodes(): array
    {
        $this->flushHeaders();
        $token = app(IssueApiToken::class)->forUser($this->owner, $this->delta->id, 'Test token')['plain'];

        return array_column($this->withToken($token)->getJson('/api/v1/access/navigation')->assertOk()->json('data'), 'code');
    }
}
