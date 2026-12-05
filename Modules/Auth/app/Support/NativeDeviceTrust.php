<?php

namespace Modules\Auth\Support;

use App\Support\ApiError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Auth\Models\TrustedDevice;
use Modules\Auth\Models\User;

/** Native trust never changes Web HttpOnly cookies or the native refresh transport. */
final class NativeDeviceTrust
{
    public const CONTRACT = 'native-device-trust-v1';

    public const HEADER = 'X-WMS-Device-Trust';

    public function enabled(Request $request): bool
    {
        return (bool) config('login_security.trusted_device.enabled', false)
            && (bool) config('login_security.trusted_device.native_enabled', false)
            && app(RefreshTokenTransport::class)->mode($request) === RefreshTokenTransport::BODY;
    }

    public function clientId(Request $request): ?string
    {
        $value = $request->header('X-Device-Id');
        if ($value === null || $value === '') {
            return null; // Legacy native clients still get OTP, never password-only admission.
        }
        if (! is_string($value) || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/Di', $value) !== 1) {
            ApiError::abort(422, 'INVALID_DEVICE_METADATA', 'Thông tin thiết bị chưa hợp lệ.');
        }

        return strtolower($value);
    }

    public function findValid(Request $request, string $email): ?TrustedDevice
    {
        $raw = $request->header(self::HEADER);

        return app(TrustedDeviceService::class)->findValidNative($email,
            is_string($raw) ? $raw : null, $this->clientId($request));
    }

    /** Bind newly-issued native challenges before any OTP verification/consumption. */
    public function challengeBinding(Request $request): array
    {
        $transport = app(RefreshTokenTransport::class)->mode($request);

        return ['transport' => $transport,
            'client_device_id' => $transport === RefreshTokenTransport::BODY ? $this->clientId($request) : null];
    }

    public function bindVerifiedInstallation(Request $request, User $user, string $installationId): void
    {
        $client = $this->clientId($request);
        $owned = DB::table('auth_client_installations')->where('id', $installationId)->where('user_id', $user->user_id)
            ->when($client !== null, fn ($q) => $q->where('client_device_id', $client))->exists();
        if (! $owned) {
            ApiError::abort(422, 'DEVICE_OTP_INVALID', 'Phiên xác minh thiết bị không khớp. Đăng nhập lại để nhận mã mới.');
        }
        $request->attributes->set('wms.installation_id', $installationId);
    }

    /** Long-lived trust is delivered only to an explicit, validated native body channel. */
    public function deliver(Request $request, JsonResponse $response, User $user, TrustedDevice $trust, string $raw): void
    {
        if (! $this->enabled($request) || ($client = $this->clientId($request)) === null) {
            return;
        }
        $this->bindVerifiedInstallation($request, $user, (string) $trust->installation_id);
        if (preg_match('/\An1\.[A-Za-z0-9_-]{43}\z/D', $raw) !== 1) {
            throw new \LogicException('Native trust credential has wrong transport.');
        }
        $body = $response->getData(true);
        $body['data']['native_device_trust'] = ['contract' => self::CONTRACT,
            'account_key' => hash('sha256', strtolower(trim((string) $user->email))),
            'user_id' => (string) $user->user_id, 'client_device_id' => $client,
            'installation_id' => (string) $trust->installation_id,
            'token' => $raw, 'expires_at' => $trust->expires_at->toIso8601String()];
        $response->setData($body);
        $response->headers->set('Cache-Control', 'no-store, private');
    }
}
