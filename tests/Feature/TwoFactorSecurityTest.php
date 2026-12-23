<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Tests\TestCase;

class TwoFactorSecurityTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_mfa_secrets_and_changes_require_recent_confirmation(): void
    {
        [$user] = $this->userWithStore();
        $this->enableMfa($user);
        $this->getJson('/user/two-factor-secret-key')->assertUnauthorized();
        $this->actingAs($user)->get(route('two-factor.settings'))->assertRedirect(route('password.confirm'));
        foreach (['/user/two-factor-secret-key', '/user/two-factor-qr-code', '/user/two-factor-recovery-codes'] as $url) {
            $this->getJson($url)->assertStatus(423);
        }
        foreach (['/user/two-factor-authentication', '/user/confirmed-two-factor-authentication', '/user/two-factor-recovery-codes'] as $url) {
            $this->postJson($url)->assertStatus(423);
        }
        $this->deleteJson('/user/two-factor-authentication')->assertStatus(423);
        $this->assertNotNull($user->fresh()->two_factor_secret);
    }

    public function test_correct_password_allows_mfa_changes_only_for_five_minutes(): void
    {
        $this->freezeTime();
        config()->set('services.google.login_only', false);
        [$user] = $this->userWithStore();
        $user->update(['password' => 'current-secure-password']);
        $this->enableMfa($user);

        $this->actingAs($user)->get(route('password.confirm'))->assertOk()->assertSeeText('Current password');
        $this->postJson(route('password.confirm.store'), ['password' => 'wrong'])->assertUnprocessable();
        $this->getJson('/user/two-factor-secret-key')->assertStatus(423);
        $this->postJson(route('password.confirm.store'), ['password' => 'current-secure-password'])->assertCreated();
        $this->getJson('/user/two-factor-secret-key')->assertOk()->assertJsonPath('secretKey', 'JBSWY3DPEHPK3PXP');
        $this->get(route('two-factor.settings'))->assertOk()->assertSeeText('audit-recovery-code');

        $this->travel(301)->seconds();
        $this->getJson('/user/two-factor-secret-key')->assertStatus(423);
        $this->deleteJson('/user/two-factor-authentication')->assertStatus(423);
        $this->postJson(route('password.confirm.store'), ['password' => 'current-secure-password'])->assertCreated();
        $this->deleteJson('/user/two-factor-authentication')->assertSuccessful();
        $this->assertNull($user->fresh()->two_factor_secret);
    }

    public function test_google_only_users_confirm_with_their_existing_authenticator(): void
    {
        config()->set('services.google.login_only', true);
        [$user] = $this->userWithStore();
        $user->update(['password' => 'disabled-local-password']);
        $this->enableMfa($user);
        $provider = $this->mock(TwoFactorAuthenticationProvider::class);
        $provider->shouldReceive('verify')->once()->with('JBSWY3DPEHPK3PXP', '654321')->andReturnFalse();
        $provider->shouldReceive('verify')->once()->with('JBSWY3DPEHPK3PXP', '123456')->andReturnTrue();

        $this->actingAs($user)->get(route('password.confirm'))->assertOk()->assertSeeText('Authenticator code');
        $this->postJson(route('password.confirm.store'), ['password' => 'disabled-local-password'])->assertUnprocessable();
        $this->getJson('/user/two-factor-secret-key')->assertStatus(423);
        $this->postJson(route('password.confirm.store'), ['password' => '654321'])->assertUnprocessable();
        $this->postJson(route('password.confirm.store'), ['password' => '123456'])->assertCreated();
        $this->getJson('/user/two-factor-recovery-codes')->assertOk()->assertJson(['audit-recovery-code']);
    }

    public function test_google_only_user_without_mfa_must_sign_in_again_to_enroll(): void
    {
        config()->set('services.google.login_only', true);
        [$user] = $this->userWithStore();
        $this->actingAs($user)->get(route('password.confirm'))->assertOk()
            ->assertSeeText('Sign out and sign in with Google again')
            ->assertDontSee('name="password"', false);
        $this->postJson('/user/two-factor-authentication')->assertStatus(423);
    }

    public function test_confirmation_attempts_are_rate_limited(): void
    {
        config()->set('services.google.login_only', false);
        $user = User::factory()->create();
        $this->actingAs($user);
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson(route('password.confirm.store'), ['password' => 'wrong'])->assertUnprocessable();
        }
        $this->postJson(route('password.confirm.store'), ['password' => 'wrong'])->assertTooManyRequests();
    }

    public function test_wrong_challenge_code_shows_an_error_on_the_challenge_page(): void
    {
        config()->set('services.google.login_only', false);
        $user = User::factory()->create(['password' => 'correct-password']);
        $this->enableMfa($user);
        $this->mock(TwoFactorAuthenticationProvider::class)->shouldReceive('verify')->andReturnFalse();

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'correct-password'])->assertRedirect(route('two-factor.login'));
        $this->get(route('two-factor.login'))->assertOk()->assertSee('<label class="text-sm font-medium" for="code">', false);

        $this->post(route('two-factor.login.store'), ['code' => '000000'])->assertRedirect(route('two-factor.login'))->assertSessionHasErrors('code');
        $this->withSession($this->serializedErrors('default', 'code', 'The provided two factor authentication code was invalid.'))
            ->get(route('two-factor.login'))->assertOk()
            ->assertSee('role="alert"', false)
            ->assertSeeText('The provided two factor authentication code was invalid.');

        $this->post(route('two-factor.login.store'), ['recovery_code' => 'not-a-code'])->assertSessionHasErrors(['recovery_code' => 'The provided two factor recovery code was invalid.']);
        $this->withSession($this->serializedErrors('default', 'recovery_code', 'The provided two factor recovery code was invalid.'))
            ->get(route('two-factor.login'))->assertSeeText('The provided two factor recovery code was invalid.');
        $this->assertGuest();
    }

    public function test_wrong_setup_code_shows_a_labelled_error_and_disable_form_asks_for_confirmation(): void
    {
        [$user] = $this->userWithStore();
        $user->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP')])->save();
        $provider = $this->mock(TwoFactorAuthenticationProvider::class);
        $provider->shouldReceive('verify')->andReturnFalse();
        $provider->shouldReceive('qrCodeUrl')->andReturn('otpauth://totp/Shopify%20Ops:user?secret=JBSWY3DPEHPK3PXP');
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => now()->timestamp]);

        $this->get(route('two-factor.settings'))->assertOk()->assertSee('<label class="block text-sm font-medium" for="two-factor-code">', false);
        $this->from(route('two-factor.settings'))->post(route('two-factor.confirm'), ['code' => '000000'])
            ->assertRedirect(route('two-factor.settings'))
            ->assertSessionHasErrorsIn('confirmTwoFactorAuthentication', 'code');
        $this->withSession($this->serializedErrors('confirmTwoFactorAuthentication', 'code', 'The provided two factor authentication code was invalid.'))
            ->get(route('two-factor.settings'))->assertOk()
            ->assertSee('aria-invalid="true"', false)
            ->assertSeeText('The provided two factor authentication code was invalid.');

        $this->enableMfa($user);
        $this->get(route('two-factor.settings'))->assertOk()->assertSee('data-confirm="Disable two-factor authentication for your account?"', false);
    }

    /**
     * Session errors in the JSON-serialized shape the session store persists between requests.
     *
     * @return array{errors: array<string, array{format: string, messages: array<string, list<string>>}>}
     */
    private function serializedErrors(string $bag, string $field, string $message): array
    {
        return ['errors' => [$bag => ['format' => ':message', 'messages' => [$field => [$message]]]]];
    }

    private function enableMfa(User $user): void
    {
        $user->forceFill([
            'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'),
            'two_factor_recovery_codes' => encrypt(json_encode(['audit-recovery-code'])),
            'two_factor_confirmed_at' => now(),
        ])->save();
    }
}
