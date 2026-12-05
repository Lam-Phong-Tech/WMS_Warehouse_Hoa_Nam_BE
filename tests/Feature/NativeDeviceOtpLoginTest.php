<?php

namespace Tests\Feature;

use App\Support\Security\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Modules\Auth\Mail\LoginOtpMail;
use Modules\Auth\Models\RefreshToken;
use Modules\Auth\Models\User;
use Modules\Auth\Models\UserMfa;
use Modules\Auth\Support\NativeDeviceTrust;
use Modules\Auth\Support\TrustedDeviceService;
use Tests\TestCase;
use Tests\TestCredentials;

class NativeDeviceOtpLoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Mail::fake();
        config(['login_security.trusted_device.enabled' => true, 'login_security.trusted_device.native_enabled' => true,
            'refresh_token.body_transport.enabled' => true, 'refresh_token.single_active_session.enabled' => true]);
    }

    private function user(): User
    {
        return User::create(['user_id' => (string) Str::uuid(), 'username' => 'native_'.Str::random(10),
            'email' => 'native.'.Str::lower(Str::random(10)).'@example.test', 'display_name' => 'Native OTP Fixture',
            'password_hash' => Hash::make(TestCredentials::PASSWORD), 'status' => 'ACTIVE', 'must_change_password' => false]);
    }

    private function headers(?string $id = null, ?string $trust = null): array
    {
        return ['X-WMS-Token-Transport' => 'body', 'X-Device-Id' => $id ?? (string) Str::uuid(),
            'X-Client-Platform' => 'IOS', 'X-Client-Type' => 'app', 'X-Device-Label' => 'Isolated iOS fixture',
            ...($trust === null ? [] : [NativeDeviceTrust::HEADER => $trust])];
    }

    private function challenge(User $u, array $headers): array
    {
        $r = $this->postJson('/api/v1/auth/login', ['email' => $u->email, 'password' => TestCredentials::PASSWORD], $headers);
        $r->assertOk()->assertJsonPath('data.device_verification_required', true)
            ->assertJsonMissingPath('data.access_token')->assertJsonMissingPath('data.refresh_token')
            ->assertJsonMissingPath('data.native_device_trust');

        return [$r->json('data.device_token'), Mail::sent(LoginOtpMail::class)->last()->otp];
    }

    private function verify(string $token, string $code, array $headers)
    {
        return $this->postJson('/api/v1/auth/device/verify', ['device_token' => $token, 'code' => $code], $headers);
    }

    private function trusted(User $u, array $headers): array
    {
        [$token,$code] = $this->challenge($u, $headers);
        $verified = $this->verify($token, $code, $headers)->assertOk();

        return [$verified, $verified->json('data.native_device_trust.token')];
    }

    public function test_new_native_device_gets_otp_without_replacing_existing_family(): void
    {
        $u = $this->user();
        $family = (string) Str::uuid();
        RefreshToken::create(['user_id' => $u->user_id, 'auth_session_id' => $family, 'token_hash' => hash('sha256', 'fixture-existing'),
            'expires_at' => now()->addHour()]);
        $this->challenge($u, $this->headers());
        $old = RefreshToken::where('auth_session_id', $family)->firstOrFail();
        $this->assertNull($old->revoked_at);
        $this->assertNull($old->replaced_by_auth_session_id);
        $this->assertSame(1, RefreshToken::where('user_id', $u->user_id)->count());
        $this->assertNull($u->fresh()->last_login_at);
    }

    public function test_valid_otp_issues_body_trust_bound_to_user_and_installation_without_trust_cookie(): void
    {
        $u = $this->user();
        $h = $this->headers();
        [$verified,$raw] = $this->trusted($u, $h);
        $verified->assertJsonPath('data.native_device_trust.contract', NativeDeviceTrust::CONTRACT)
            ->assertJsonPath('data.native_device_trust.user_id', (string) $u->user_id)
            ->assertJsonPath('data.native_device_trust.client_device_id', $h['X-Device-Id'])
            ->assertJsonPath('data.native_device_trust.account_key', hash('sha256', strtolower($u->email)))
            ->assertJsonPath('data.refresh_token', fn ($v) => is_string($v) && $v !== '');
        $this->assertMatchesRegularExpression('/\An1\.[A-Za-z0-9_-]{43}\z/D', $raw);
        $this->assertNull($verified->getCookie(app(TrustedDeviceService::class)->cookieName($u->email)));
        $this->assertDatabaseHas('trusted_devices', ['user_id' => $u->user_id, 'token_hash' => hash('sha256', $raw)]);
        $this->assertDatabaseMissing('trusted_devices', ['token_hash' => $raw]);
    }

    public function test_known_native_device_skips_device_otp_but_still_checks_password(): void
    {
        $u = $this->user();
        $h = $this->headers();
        [, $raw] = $this->trusted($u, $h);
        $h[NativeDeviceTrust::HEADER] = $raw;
        $this->postJson('/api/v1/auth/login', ['email' => $u->email, 'password' => TestCredentials::PASSWORD], $h)
            ->assertOk()->assertJsonMissingPath('data.device_verification_required')->assertJsonPath('data.access_token', fn ($v) => is_string($v));
        $this->postJson('/api/v1/auth/login', ['email' => $u->email, 'password' => 'wrong-fixture-only'], $h)->assertStatus(401);
    }

    public function test_native_credential_cannot_be_reused_for_a_different_installation(): void
    {
        $u = $this->user();
        $h = $this->headers();
        [, $raw] = $this->trusted($u, $h);
        $this->challenge($u, $this->headers((string) Str::uuid(), $raw));
    }

    public function test_native_credential_cannot_be_reused_by_another_account(): void
    {
        $a = $this->user();
        $h = $this->headers();
        [, $raw] = $this->trusted($a, $h);
        $this->challenge($this->user(), [...$h, NativeDeviceTrust::HEADER => $raw]);
    }

    public function test_native_credential_is_never_accepted_as_a_web_trust_cookie(): void
    {
        $u = $this->user();
        [, $raw] = $this->trusted($u, $this->headers());
        $name = app(TrustedDeviceService::class)->cookieName($u->email);
        $this->withCookie($name, $raw)->postJson('/api/v1/auth/login', ['email' => $u->email, 'password' => TestCredentials::PASSWORD])
            ->assertOk()->assertJsonPath('data.device_verification_required', true)->assertJsonMissingPath('data.access_token');
    }

    public function test_old_native_client_cannot_bypass_otp_by_omitting_device_metadata(): void
    {
        $u = $this->user();
        $h = ['X-WMS-Token-Transport' => 'body'];
        [$t,$c] = $this->challenge($u, $h);
        $this->verify($t, $c, $h)->assertOk()->assertJsonMissingPath('data.native_device_trust')
            ->assertJsonPath('data.access_token', fn ($v) => is_string($v));
        $this->challenge($u, $h);
    }

    public function test_changing_client_platform_label_does_not_bypass_native_enforcement(): void
    {
        $this->challenge($this->user(), [...$this->headers(), 'X-Client-Platform' => 'WEB']);
    }

    public function test_legacy_native_resend_without_transport_header_works_but_verification_stays_body_only(): void
    {
        $u = $this->user();
        $h = ['X-WMS-Token-Transport' => 'body'];
        [$t] = $this->challenge($u, $h);
        $this->travel(61)->seconds();
        $this->postJson('/api/v1/auth/device/resend', ['device_token' => $t])->assertOk();
        $new = Mail::sent(LoginOtpMail::class)->last()->otp;
        $this->verify($t, $new, [])->assertStatus(422)->assertJsonMissingPath('data.access_token');
        $this->verify($t, $new, $h)->assertOk();
        $this->travelBack();
    }

    public function test_otp_cannot_be_consumed_on_a_different_native_device(): void
    {
        $u = $this->user();
        $h = $this->headers();
        [$t,$c] = $this->challenge($u, $h);
        $this->verify($t, $c, $this->headers())->assertStatus(422)->assertJsonMissingPath('data.access_token');
        $this->assertSame(0, RefreshToken::where('user_id', $u->user_id)->count());
        $this->verify($t, $c, $h)->assertOk();
    }

    public function test_native_challenge_cannot_be_downgraded_to_cookie_transport(): void
    {
        $u = $this->user();
        $h = $this->headers();
        [$t,$c] = $this->challenge($u, $h);
        $this->verify($t, $c, [])->assertStatus(422)->assertJsonMissingPath('data.access_token');
        $this->verify($t, $c, $h)->assertOk();
    }

    public function test_wrong_otp_does_not_create_session_and_correct_otp_can_still_complete(): void
    {
        $u = $this->user();
        $h = $this->headers();
        [$t,$c] = $this->challenge($u, $h);
        $this->verify($t, $c === '000000' ? '111111' : '000000', $h)->assertStatus(422)->assertJsonMissingPath('data.access_token');
        $this->assertSame(0, RefreshToken::where('user_id', $u->user_id)->count());
        $this->verify($t, $c, $h)->assertOk();
    }

    public function test_used_otp_challenge_cannot_issue_a_second_session(): void
    {
        $u = $this->user();
        $h = $this->headers();
        [$t,$c] = $this->challenge($u, $h);
        $this->verify($t, $c, $h)->assertOk();
        $count = RefreshToken::where('user_id', $u->user_id)->count();
        $this->verify($t, $c, $h)->assertStatus(422)->assertJsonMissingPath('data.access_token');
        $this->assertSame($count, RefreshToken::where('user_id', $u->user_id)->count());
    }

    public function test_expired_challenge_does_not_issue_credentials(): void
    {
        $u = $this->user();
        $h = $this->headers();
        [$t,$c] = $this->challenge($u, $h);
        $this->travel(6)->minutes();
        $this->verify($t, $c, $h)->assertStatus(422)->assertJsonMissingPath('data.native_device_trust');
        $this->assertSame(0, RefreshToken::where('user_id', $u->user_id)->count());
        $this->travelBack();
    }

    public function test_password_changed_after_challenge_invalidates_even_the_correct_otp(): void
    {
        $u = $this->user();
        $h = $this->headers();
        [$t,$c] = $this->challenge($u, $h);
        $u->forceFill(['password_hash' => Hash::make('changed-isolated-fixture-only')])->save();
        $this->verify($t, $c, $h)->assertStatus(422)->assertJsonMissingPath('data.access_token');
        $this->assertSame(0, RefreshToken::where('user_id', $u->user_id)->count());
    }

    public function test_password_changed_after_challenge_blocks_resend_without_another_email(): void
    {
        $u = $this->user();
        $h = $this->headers();
        [$t] = $this->challenge($u, $h);
        $u->forceFill(['password_hash' => Hash::make('changed-isolated-fixture-only')])->save();
        $this->travel(61)->seconds();
        $this->postJson('/api/v1/auth/device/resend', ['device_token' => $t], $h)->assertStatus(422);
        Mail::assertSentCount(1);
        $this->travelBack();
    }

    public function test_resend_keeps_cooldown_and_invalidates_the_previous_code(): void
    {
        $u = $this->user();
        $h = $this->headers();
        [$t,$c] = $this->challenge($u, $h);
        $this->postJson('/api/v1/auth/device/resend', ['device_token' => $t], $h)->assertStatus(429);
        $this->travel(61)->seconds();
        $this->postJson('/api/v1/auth/device/resend', ['device_token' => $t], $h)->assertOk();
        $new = Mail::sent(LoginOtpMail::class)->last()->otp;
        if ($new !== $c) {
            $this->verify($t, $c, $h)->assertStatus(422);
        }
        $this->verify($t, $new, $h)->assertOk();
        $this->travelBack();
    }

    public function test_another_device_cannot_trigger_resend(): void
    {
        $u = $this->user();
        $h = $this->headers();
        [$t,$c] = $this->challenge($u, $h);
        $this->travel(61)->seconds();
        $this->postJson('/api/v1/auth/device/resend', ['device_token' => $t], $this->headers())->assertStatus(422);
        Mail::assertSentCount(1);
        $this->verify($t, $c, $h)->assertOk();
        $this->travelBack();
    }

    public function test_revoked_trust_requires_new_otp(): void
    {
        $u = $this->user();
        $h = $this->headers();
        [, $raw] = $this->trusted($u, $h);
        DB::table('trusted_devices')->where('user_id', $u->user_id)->update(['revoked_at' => now()]);
        $this->challenge($u, [...$h, NativeDeviceTrust::HEADER => $raw]);
    }

    public function test_expired_trust_requires_new_otp(): void
    {
        $u = $this->user();
        $h = $this->headers();
        [, $raw] = $this->trusted($u, $h);
        DB::table('trusted_devices')->where('user_id', $u->user_id)->update(['expires_at' => now()->subMinute()]);
        $this->challenge($u, [...$h, NativeDeviceTrust::HEADER => $raw]);
    }

    public function test_rollout_off_keeps_existing_body_contract_and_does_not_change_web_enforcement(): void
    {
        config(['login_security.trusted_device.native_enabled' => false]);
        $u = $this->user();
        $this->postJson('/api/v1/auth/login', ['email' => $u->email, 'password' => TestCredentials::PASSWORD], $this->headers())
            ->assertOk()->assertJsonMissingPath('data.device_verification_required')->assertJsonMissingPath('data.native_device_trust');
        $this->postJson('/api/v1/auth/login', ['email' => $u->email, 'password' => TestCredentials::PASSWORD])
            ->assertOk()->assertJsonPath('data.device_verification_required', true);
    }

    public function test_native_mfa_still_requires_second_factor_then_can_issue_native_trust(): void
    {
        $u = $this->user();
        $h = $this->headers();
        $secret = 'JBSWY3DPEHPK3PXP';
        UserMfa::create(['user_id' => $u->user_id, 'secret' => $secret, 'confirmed_at' => now()]);
        $first = $this->postJson('/api/v1/auth/login', ['email' => $u->email, 'password' => TestCredentials::PASSWORD], $h)
            ->assertOk()->assertJsonPath('data.mfa_required', true)->assertJsonMissingPath('data.access_token');
        Mail::assertNothingSent();
        $this->postJson('/api/v1/auth/mfa/verify', ['mfa_token' => $first->json('data.mfa_token'), 'code' => Totp::code($secret)], $h)
            ->assertOk()->assertJsonPath('data.native_device_trust.contract', NativeDeviceTrust::CONTRACT)
            ->assertJsonPath('data.native_device_trust.client_device_id', $h['X-Device-Id']);
    }

    public function test_native_rotation_keeps_channel_and_expires_previous_secret_after_grace(): void
    {
        $u = $this->user();
        $h = $this->headers();
        [, $old] = $this->trusted($u, $h);
        DB::table('trusted_devices')->where('user_id', $u->user_id)->update(['trusted_at' => now()->subDays(8)]);
        $rotated = $this->postJson('/api/v1/auth/login', ['email' => $u->email, 'password' => TestCredentials::PASSWORD],
            [...$h, NativeDeviceTrust::HEADER => $old])->assertOk();
        $new = $rotated->json('data.native_device_trust.token');
        $this->assertNotSame($old, $new);
        $this->assertStringStartsWith('n1.', $new);
        $service = app(TrustedDeviceService::class);
        $this->assertNotNull($service->findValidNative($u->email, $old, $h['X-Device-Id']));
        $this->assertNull($service->findValid($u->email, $new));
        $this->travel(11)->minutes();
        $this->assertNull($service->findValidNative($u->email, $old, $h['X-Device-Id']));
        $this->assertNotNull($service->findValidNative($u->email, $new, $h['X-Device-Id']));
        $this->travelBack();
    }
}
