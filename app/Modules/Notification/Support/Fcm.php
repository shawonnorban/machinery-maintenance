<?php

declare(strict_types=1);

namespace App\Modules\Notification\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Firebase Cloud Messaging, HTTP v1 (2026-12-03: notifications to the phone).
 * The server signs in with the Firebase project's service-account key — a
 * JSON file the operator keeps on the server, named by FCM_CREDENTIALS (a
 * path, absolute or under storage/app) — and sends one message per phone.
 * Without the key nothing is sent and nothing fails: the in-app copy stands.
 */
final class Fcm
{
    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    /** A token FCM says is gone (uninstalled, signed out elsewhere): the device row is removed. */
    public const GONE = 'GONE';

    public static function enabled(): bool
    {
        return self::credentials() !== null;
    }

    /**
     * Sends one message to one phone. True when FCM took it; self::GONE when
     * the token is no longer valid; false on any other failure (logged).
     *
     * @param  array<string, mixed>  $message  the v1 `message` without `token`
     */
    public static function send(string $token, array $message): bool|string
    {
        $key = self::credentials();
        if ($key === null) {
            return false;
        }
        try {
            $response = Http::withToken(self::accessToken($key))->acceptJson()->timeout(10)
                ->post("https://fcm.googleapis.com/v1/projects/{$key['project_id']}/messages:send", ['message' => ['token' => $token] + $message]);
        } catch (\Throwable $e) {
            Log::warning('fcm send failed', ['error' => $e->getMessage()]);

            return false;
        }
        if ($response->successful()) {
            return true;
        }
        $status = (string) ($response->json('error.status') ?? '');
        $code = (string) collect($response->json('error.details') ?? [])->pluck('errorCode')->filter()->first();
        if ($response->status() === 404 || $code === 'UNREGISTERED' || ($status === 'INVALID_ARGUMENT' && str_contains((string) $response->json('error.message'), 'token'))) {
            return self::GONE;
        }
        if ($response->status() === 401) {
            Cache::forget(self::cacheKey($key));
        }
        Log::info('fcm not delivered', ['status' => $response->status(), 'error' => $status ?: $response->body()]);

        return false;
    }

    /** @return array{project_id: string, client_email: string, private_key: string, token_uri?: string}|null */
    private static function credentials(): ?array
    {
        $path = (string) config('services.fcm.credentials');
        if ($path === '') {
            return null;
        }
        $file = str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) ? $path : storage_path('app/'.ltrim($path, '/'));
        if (! is_readable($file)) {
            return null;
        }
        $key = json_decode((string) file_get_contents($file), true);

        return is_array($key) && isset($key['project_id'], $key['client_email'], $key['private_key']) ? $key : null;
    }

    /** A Google OAuth access token for FCM, from a JWT signed with the key; kept 50 minutes. @param array<string, string> $key */
    private static function accessToken(array $key): string
    {
        return Cache::remember(self::cacheKey($key), 3000, function () use ($key): string {
            $now = time();
            $b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
            $head = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
            $claims = $b64(json_encode(['iss' => $key['client_email'], 'scope' => self::SCOPE, 'aud' => $key['token_uri'] ?? 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3600]));
            $signature = '';
            if (! openssl_sign("{$head}.{$claims}", $signature, $key['private_key'], OPENSSL_ALGO_SHA256)) {
                throw new RuntimeException('FCM key could not sign.');
            }
            $response = Http::asForm()->timeout(10)->post($key['token_uri'] ?? 'https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => "{$head}.{$claims}.".$b64($signature),
            ]);
            $token = (string) $response->json('access_token');
            if ($token === '') {
                throw new RuntimeException('FCM sign-in refused: '.$response->body());
            }

            return $token;
        });
    }

    /** @param array<string, string> $key */
    private static function cacheKey(array $key): string
    {
        return 'fcm-token-'.sha1($key['client_email']);
    }
}
