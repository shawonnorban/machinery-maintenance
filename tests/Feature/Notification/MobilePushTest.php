<?php

declare(strict_types=1);

namespace Tests\Feature\Notification;

use App\Modules\Api\Actions\IssueApiToken;
use App\Modules\Identity\Models\User;
use App\Modules\Notification\Models\PushDevice;
use App\Modules\Notification\Services\NotificationDispatcher;
use App\Modules\Notification\Support\MobilePush;
use App\Modules\Tenancy\Models\Company;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Support\TenantFixture;
use Tests\TestCase;

/**
 * Notifications to the phone (user, 2026-12-03: every notification): the
 * app keeps its phone's token on sign-in; each bell notification then goes
 * to FCM for the person's phones, under the channel the phone files it in;
 * a token FCM no longer knows is forgotten; without the Firebase key nothing
 * is sent and nothing fails.
 */
class MobilePushTest extends TestCase
{
    use RefreshDatabase;

    private Company $delta;

    private User $manager;

    private string $keyFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->delta = TenantFixture::company('Delta Apparels Ltd', 'DAL');
        TenantFixture::factory($this->delta, 'Dhaka Unit 1', 'DHK');
        TenantFixture::actingAsTenant($this->delta);
        $this->manager = TenantFixture::user($this->delta, 'MAINTENANCE_MANAGER', 'mm@delta.test');

        // A made-up Firebase service-account key, as the operator would keep on the server.
        $pem = '';
        openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]), $pem);
        $this->keyFile = tempnam(sys_get_temp_dir(), 'fcm').'.json';
        file_put_contents($this->keyFile, json_encode(['type' => 'service_account', 'project_id' => 'annotech-test', 'client_email' => 'push@annotech-test.iam.gserviceaccount.com', 'private_key' => $pem, 'token_uri' => 'https://oauth2.googleapis.com/token']));
    }

    protected function tearDown(): void
    {
        @unlink($this->keyFile);
        parent::tearDown();
    }

    public function test_the_phone_is_kept_and_every_notification_reaches_it(): void
    {
        $api = fn () => $this->withToken(app(IssueApiToken::class)->forUser($this->manager, $this->delta->id, 'Phone')['plain']);
        $token = str_repeat('fcm-token-', 6);
        $api()->postJson('/api/v1/push-devices', ['token' => 'short'])->assertUnprocessable();
        $api()->postJson('/api/v1/push-devices', ['token' => $token, 'app_version' => '0.13.0'])->assertOk();
        $api()->postJson('/api/v1/push-devices', ['token' => $token, 'app_version' => '0.13.0'])->assertOk();
        $this->assertSame(1, PushDevice::query()->count());

        // Without the key: nothing goes out, the notification stands.
        // One fake for the whole test (later Http::fake calls only add behind it): FCM answers with $fcm.
        $fcm = Http::response(['name' => 'projects/annotech-test/messages/1']);
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.test', 'expires_in' => 3600]),
            'fcm.googleapis.com/*' => function () use (&$fcm) {
                return $fcm;
            },
        ]);
        config(['services.fcm.credentials' => null]);
        app(NotificationDispatcher::class)->send($this->manager, 'BREAKDOWN_REPORTED', ['asset' => 'SEW-1', 'number' => 'BD-1', 'problem' => 'Motor hums'], 'WARNING');
        Http::assertNothingSent();

        // With it: signed in to Google, then one message to the phone, read in the person's language.
        config(['services.fcm.credentials' => $this->keyFile]);
        $n = app(NotificationDispatcher::class)->send($this->manager, 'BREAKDOWN_REPORTED', ['asset' => 'SEW-1', 'number' => 'BD-2', 'problem' => 'Needle broke'], 'WARNING');
        Http::assertSent(function (HttpRequest $r) use ($token, $n): bool {
            if (! str_contains($r->url(), 'fcm.googleapis.com/v1/projects/annotech-test/messages:send')) {
                return false;
            }
            $m = $r['message'];

            return $m['token'] === $token && $m['notification']['title'] === $n->title && $m['data']['notification_id'] === $n->id
                && $m['data']['event_type'] === 'BREAKDOWN_REPORTED' && $m['android']['notification']['channel_id'] === MobilePush::channel('notification', 'BREAKDOWN_REPORTED')
                && $r->hasHeader('Authorization', 'Bearer ya29.test');
        });
        $this->assertNotNull(PushDevice::query()->value('last_sent_at'));

        // A phone FCM no longer knows is forgotten.
        $fcm = Http::response(['error' => ['status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]]], 404);
        app(NotificationDispatcher::class)->send($this->manager, 'BREAKDOWN_REPORTED', ['asset' => 'SEW-1', 'number' => 'BD-3', 'problem' => 'x'], 'WARNING');
        $this->assertSame(0, PushDevice::query()->count());

        // Signing out drops the phone.
        $api()->postJson('/api/v1/push-devices', ['token' => $token])->assertOk();
        $api()->deleteJson('/api/v1/push-devices', ['token' => $token])->assertNoContent();
        $this->assertSame(0, PushDevice::query()->count());
    }

    public function test_the_channel_follows_the_kind_and_every_push_rings(): void
    {
        $this->assertSame('chat', MobilePush::channel('chat'));
        $this->assertSame('approvals', MobilePush::channel('notification', 'APPROVAL_REQUESTED'));
        $this->assertSame('general', MobilePush::channel('notification', 'BREAKDOWN_REPORTED'));
        $this->assertSame('trips', MobilePush::channel('notification', 'TMS_TRIP_ASSIGNED'));
        // With sound, day and night (the user, 2026-12-03).
        $this->assertTrue(MobilePush::message('t', 'b', 'general', 'x', [])['android']['notification']['default_sound']);
    }
}
