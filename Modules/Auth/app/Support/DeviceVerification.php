<?php

namespace Modules\Auth\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Modules\Auth\Models\User;

class DeviceVerification
{
    private const CACHE_PREFIX = 'login-device-verify:';

    private const RESEND_COOLDOWN_PREFIX = 'login-device-verify:cooldown:';

    private const RESEND_HOURLY_PREFIX = 'login-device-verify:hourly:';

    public function __construct(
        private readonly LoginOtpService $otpService,
    ) {}

    /**
     * @return array{device_token: string, masked_email: string, expires_in: int}
     */
    public function issue(User $user, string $installationId, string $ip, ?array $binding = null): array
    {
        $deviceToken = Str::random(64);
        $ttl = max(60, (int) config('login_security.device_otp.challenge_ttl_seconds', 300));
        $cooldown = max(1, (int) config('login_security.device_otp.resend_cooldown_seconds', 60));

        $issuedOtp = $this->otpService->issue($user, 'DEVICE', $ip);

        Cache::put($this->cacheKey($deviceToken), [
            'user_id' => (string) $user->user_id,
            'credential_fingerprint' => hash('sha256', (string) $user->password_hash),
            'installation_id' => $installationId,
            'otp_id' => $issuedOtp['otp_id'],
            'attempts' => 0,
            'ip' => $ip,
            'expires_at' => now()->getTimestamp() + $ttl,
            ...($binding === null ? [] : ['binding' => $binding]),
        ], $ttl);

        Cache::put(
            self::RESEND_COOLDOWN_PREFIX.$this->tokenHash($deviceToken),
            now()->getTimestamp() + $cooldown,
            $cooldown,
        );

        return [
            'device_token' => $deviceToken,
            'masked_email' => LoginStepUp::maskEmail((string) $user->email),
            'expires_in' => $ttl,
        ];
    }

    /**
     * @return array{
     *     ok: bool,
     *     user: ?User,
     *     installation_id: ?string,
     *     attempts_left: int,
     *     locked: bool,
     *     expired: bool
     * }
     */
    public function verify(string $deviceToken, string $code, ?array $binding = null): array
    {
        return Cache::lock($this->cacheKey($deviceToken).':guard', 60)->block(3,
            fn () => $this->verifyOnce($deviceToken, $code, $binding));
    }

    private function verifyOnce(string $deviceToken, string $code, ?array $binding): array
    {
        $key = $this->cacheKey($deviceToken);
        $payload = Cache::get($key);

        if (is_array($payload) && ! $this->bindingMatches($payload, $binding)) {
            return ['ok' => false, 'user' => null, 'installation_id' => null,
                'attempts_left' => 0, 'locked' => false, 'expired' => true];
        }
        if (! is_array($payload) || (($payload['expires_at'] ?? 0) <= now()->getTimestamp())) {
            Cache::forget($key);

            return [
                'ok' => false,
                'user' => null,
                'installation_id' => null,
                'attempts_left' => 0,
                'locked' => false,
                'expired' => true,
            ];
        }

        $otpId = (string) ($payload['otp_id'] ?? '');
        $initialUser = User::query()->find((string) ($payload['user_id'] ?? ''));
        if (! $this->credentialCurrent($payload, $initialUser)) {
            if ($otpId !== '') {
                $this->otpService->invalidate($otpId);
            }
            Cache::forget($key);

            return ['ok' => false, 'user' => null, 'installation_id' => null,
                'attempts_left' => 0, 'locked' => false, 'expired' => true];
        }
        $maxAttempts = max(1, (int) config('login_security.device_otp.max_attempts', 5));
        $ttl = max(60, (int) config('login_security.device_otp.challenge_ttl_seconds', 300));
        $valid = $otpId !== '' && $this->otpService->verify($otpId, $code);

        if (! $valid) {
            $attempts = ((int) ($payload['attempts'] ?? 0)) + 1;
            $locked = $attempts >= $maxAttempts;
            if ($locked) {
                if ($otpId !== '') {
                    $this->otpService->invalidate($otpId);
                }
                Cache::forget($key);
            } else {
                $payload['attempts'] = $attempts;
                Cache::put($key, $payload, $ttl);
            }

            return [
                'ok' => false,
                'user' => null,
                'installation_id' => null,
                'attempts_left' => max(0, $maxAttempts - $attempts),
                'locked' => $locked,
                'expired' => false,
            ];
        }

        if (! $this->otpService->consumeDeviceOnce($otpId)) {
            Cache::forget($key);

            return ['ok' => false, 'user' => null, 'installation_id' => null,
                'attempts_left' => 0, 'locked' => false, 'expired' => true];
        }

        $user = User::query()->find((string) ($payload['user_id'] ?? ''));
        if (! $this->credentialCurrent($payload, $user)) {
            Cache::forget($key);

            return [
                'ok' => false,
                'user' => null,
                'installation_id' => null,
                'attempts_left' => 0,
                'locked' => false,
                'expired' => true,
            ];
        }

        $installationId = (string) ($payload['installation_id'] ?? '');
        Cache::forget($key);

        return [
            'ok' => true,
            'user' => $user,
            'installation_id' => $installationId,
            'attempts_left' => max(0, $maxAttempts - (int) ($payload['attempts'] ?? 0)),
            'locked' => false,
            'expired' => false,
        ];
    }

    /**
     * @return array{ok: bool, expires_in: int, retry_after: int, rate_limited: bool, expired: bool}
     */
    public function resend(string $deviceToken, ?array $binding = null): array
    {
        return Cache::lock($this->cacheKey($deviceToken).':guard', 60)->block(3,
            fn () => $this->resendOnce($deviceToken, $binding));
    }

    private function resendOnce(string $deviceToken, ?array $binding): array
    {
        $key = $this->cacheKey($deviceToken);
        $payload = Cache::get($key);
        $ttl = max(60, (int) config('login_security.device_otp.challenge_ttl_seconds', 300));
        $cooldown = max(1, (int) config('login_security.device_otp.resend_cooldown_seconds', 60));
        $maxPerHour = max(1, (int) config('login_security.device_otp.max_per_hour', 5));

        if (is_array($payload) && ! $this->resendBindingMatches($payload, $binding)) {
            return ['ok' => false, 'expires_in' => 0, 'retry_after' => 0,
                'rate_limited' => false, 'expired' => true];
        }
        if (! is_array($payload) || (($payload['expires_at'] ?? 0) <= now()->getTimestamp())) {
            Cache::forget($key);

            return [
                'ok' => false,
                'expires_in' => 0,
                'retry_after' => 0,
                'rate_limited' => false,
                'expired' => true,
            ];
        }

        $cooldownKey = self::RESEND_COOLDOWN_PREFIX.$this->tokenHash($deviceToken);
        $cooldownUntil = (int) Cache::get($cooldownKey, 0);
        $now = now()->getTimestamp();

        if ($cooldownUntil > $now) {
            return [
                'ok' => false,
                'expires_in' => max(0, ((int) $payload['expires_at']) - $now),
                'retry_after' => $cooldownUntil - $now,
                'rate_limited' => true,
                'expired' => false,
            ];
        }

        $userId = (string) ($payload['user_id'] ?? '');
        $hourlyKey = self::RESEND_HOURLY_PREFIX.hash('sha256', $userId);
        $hourlyCount = (int) Cache::get($hourlyKey, 0);

        if ($hourlyCount >= $maxPerHour) {
            return [
                'ok' => false,
                'expires_in' => max(0, ((int) $payload['expires_at']) - $now),
                'retry_after' => $cooldown,
                'rate_limited' => true,
                'expired' => false,
            ];
        }

        $user = User::query()->find($userId);
        if (! $this->credentialCurrent($payload, $user)) {
            Cache::forget($key);

            return [
                'ok' => false,
                'expires_in' => 0,
                'retry_after' => 0,
                'rate_limited' => false,
                'expired' => true,
            ];
        }

        $issuedOtp = $this->otpService->issue($user, 'DEVICE', (string) ($payload['ip'] ?? '127.0.0.1'));
        $payload['otp_id'] = $issuedOtp['otp_id'];
        $payload['expires_at'] = $now + $ttl;
        Cache::put($key, $payload, $ttl);
        Cache::put($cooldownKey, $now + $cooldown, $cooldown);
        Cache::put($hourlyKey, $hourlyCount + 1, 3600);

        return [
            'ok' => true,
            'expires_in' => $ttl,
            'retry_after' => 0,
            'rate_limited' => false,
            'expired' => false,
        ];
    }

    private function resendBindingMatches(array $payload, ?array $binding): bool
    {
        if ($this->bindingMatches($payload, $binding)) {
            return true;
        }

        // Older native apps marked login/verify as body but omitted the marker
        // on resend. Resend issues no session/trust credential. Verification
        // still requires the original body channel, including after this resend.
        return ($payload['binding'] ?? null) === ['transport' => RefreshTokenTransport::BODY, 'client_device_id' => null]
            && $binding === ['transport' => RefreshTokenTransport::COOKIE, 'client_device_id' => null];
    }

    private function credentialCurrent(array $payload, ?User $user): bool
    {
        return $user !== null && $user->status === 'ACTIVE'
            && (! array_key_exists('credential_fingerprint', $payload)
                || hash_equals((string) $payload['credential_fingerprint'], hash('sha256', (string) $user->password_hash)));
    }

    private function bindingMatches(array $payload, ?array $binding): bool
    {
        if (! array_key_exists('binding', $payload)) {
            return true; // Existing cookie challenges retain their original contract.
        }

        return is_array($binding) && $payload['binding'] === $binding;
    }

    public function tokenHash(string $token): string
    {
        return hash('sha256', trim($token));
    }

    private function cacheKey(string $token): string
    {
        return self::CACHE_PREFIX.$this->tokenHash($token);
    }
}
