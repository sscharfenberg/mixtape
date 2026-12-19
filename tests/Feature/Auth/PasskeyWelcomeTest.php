<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Features;
use Laravel\Fortify\RecoveryCode;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\RegistersPasskeys;
use Tests\Support\SoftwareAuthenticator;
use Tests\TestCase;

/**
 * The welcome toast's passkey offer (FlashesWelcome) — the one place passkeys are advertised.
 *
 * Offered after a PASSWORD sign-in by an account that holds no passkey, on either of the two
 * password paths (with and without a two-factor code); never to an account that has one, and
 * never while the feature is off. The toast carrying it stays longer and links to the
 * dashboard's passkey section. A passkey sign-in's own toast is PasskeyLoginTest's.
 */
class PasskeyWelcomeTest extends TestCase
{
    use RefreshDatabase;
    use RegistersPasskeys;

    /** Sign Ada in with her password, the way the login page does. */
    private function signInWithPassword(): TestResponse
    {
        return $this->post('/login', ['name' => 'Ada', 'password' => 's3cret-pass']);
    }

    /** Ada, with a password and nothing else. */
    private function ada(): User
    {
        return User::factory()->create(['name' => 'Ada', 'password' => Hash::make('s3cret-pass')]);
    }

    public function test_a_password_sign_in_without_a_passkey_is_offered_one(): void
    {
        $this->ada();

        $this->signInWithPassword()
            ->assertSessionHas('message', __('flash.login.welcome_passkey', ['name' => 'Ada']))
            ->assertSessionHas('duration', 12000)
            ->assertSessionHas('action', [
                'label' => __('flash.login.passkey_action'),
                'href' => '/dashboard#passkeysSection',
            ]);
    }

    public function test_an_account_that_has_a_passkey_gets_the_plain_greeting(): void
    {
        $this->registerPasskey($this->ada(), SoftwareAuthenticator::forApp());

        $this->signInWithPassword()
            ->assertSessionHas('message', __('flash.login.welcome', ['name' => 'Ada']))
            ->assertSessionHas('duration', 3000)
            ->assertSessionMissing('action');
    }

    public function test_the_two_factor_path_greets_and_offers_too(): void
    {
        $secret = (new Google2FA)->generateSecretKey();
        $this->ada()->forceFill([
            'two_factor_secret' => encrypt($secret),
            'two_factor_recovery_codes' => encrypt(json_encode(
                Collection::times(8, fn () => RecoveryCode::generate())->all()
            )),
            'two_factor_confirmed_at' => now(),
        ])->save();

        $this->postJson('/login', ['name' => 'Ada', 'password' => 's3cret-pass'])
            ->assertJson(['two_factor' => true])
            ->assertSessionMissing('message');

        $this->postJson('/two-factor-challenge', ['code' => (new Google2FA)->getCurrentOtp($secret)])
            ->assertOk()
            ->assertSessionHas('message', __('flash.login.welcome_passkey', ['name' => 'Ada']))
            ->assertSessionHas('action.href', '/dashboard#passkeysSection');
    }

    public function test_nothing_is_offered_while_the_feature_is_off(): void
    {
        config(['fortify.features' => array_values(array_filter(
            config('fortify.features'),
            fn ($feature) => $feature !== Features::passkeys(),
        ))]);
        $this->ada();

        $this->signInWithPassword()
            ->assertSessionHas('message', __('flash.login.welcome', ['name' => 'Ada']))
            ->assertSessionMissing('action');
    }
}
