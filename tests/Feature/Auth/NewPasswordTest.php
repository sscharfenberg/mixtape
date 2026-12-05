<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Laravel\Fortify\RecoveryCode;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * Setting a new password from a reset link (`POST /reset-password`, NewPasswordController).
 *
 * THREE THINGS A RESET MUST NOT DO, each of which it once could without anything failing:
 *
 *   - SIGN IN AN ACCOUNT THAT HAS 2FA. The link proves control of the mailbox and nothing more,
 *     so a session from it would make the mailbox alone enough to get past a second factor. Such
 *     an account goes to the login form, where the challenge still applies.
 *   - SAY WHICH ADDRESSES HAVE ACCOUNTS. An unknown address and a bad token are one outcome to an
 *     honest reader, so they get one answer — on submit and in live validation alike.
 *   - LEAVE THE OLD SESSIONS SIGNED IN. They were opened with the password being replaced.
 */
class NewPasswordTest extends TestCase
{
    use RefreshDatabase;

    /** The new password every reset here sets — strong enough for the zxcvbn gate. */
    private const NEW_PASSWORD = 'Str0ng-New-Passphrase!42';

    /** A user with a known old password, so a test can tell whether the reset happened. */
    private function user(array $attributes = []): User
    {
        return User::factory()->create(['password' => Hash::make('the-old-password'), ...$attributes]);
    }

    /** Enrol and confirm 2FA on a user, the way Fortify's enable + confirm actions persist it. */
    private function enrollTwoFactor(User $user): void
    {
        $user->forceFill([
            'two_factor_secret' => encrypt((new Google2FA)->generateSecretKey()),
            'two_factor_recovery_codes' => encrypt(json_encode([RecoveryCode::generate()])),
            'two_factor_confirmed_at' => now(),
        ])->save();
    }

    /** A complete, valid reset form for `$user`, with a real token from the broker. */
    private function payload(User $user, array $overrides = []): array
    {
        return [
            'token' => Password::broker(config('fortify.passwords'))->createToken($user),
            'email' => $user->email,
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
            ...$overrides,
        ];
    }

    /** Write a session row as the database session handler would, signed in as `$userId`. */
    private function sessionRow(string $id, ?string $userId): void
    {
        DB::table('sessions')->insert([
            'id' => $id,
            'user_id' => $userId,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'test',
            'payload' => base64_encode(serialize([])),
            'last_activity' => now()->getTimestamp(),
        ]);
    }

    public function test_an_account_without_two_factor_is_signed_in_and_lands_on_the_dashboard(): void
    {
        $user = $this->user();

        $this->post('/reset-password', $this->payload($user))
            ->assertRedirect(config('fortify.home'))
            ->assertSessionHas('type', 'success');

        $this->assertAuthenticatedAs($user);
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->fresh()->password));
    }

    public function test_an_account_with_two_factor_is_sent_to_the_login_form_signed_out(): void
    {
        $user = $this->user();
        $this->enrollTwoFactor($user);

        $this->post('/reset-password', $this->payload($user))
            ->assertRedirect('/login')
            ->assertSessionHas('message', __('passwords.reset'))
            ->assertSessionHas('type', 'success');

        $this->assertGuest();
        // The reset itself still happened — only the sign-in is withheld.
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->fresh()->password));
    }

    public function test_an_abandoned_two_factor_enrolment_does_not_hold_the_account_back(): void
    {
        // Same question the login pipeline asks: a secret that was never confirmed is not 2FA.
        $user = $this->user();
        $this->enrollTwoFactor($user);
        $user->forceFill(['two_factor_confirmed_at' => null])->save();

        $this->post('/reset-password', $this->payload($user))->assertRedirect(config('fortify.home'));

        $this->assertAuthenticatedAs($user);
    }

    public function test_a_reset_confirms_an_unconfirmed_address(): void
    {
        Event::fake([Verified::class]);
        $user = $this->user(['email_verified_at' => null]);

        $this->post('/reset-password', $this->payload($user))->assertRedirect(config('fortify.home'));

        $this->assertNotNull($user->fresh()->email_verified_at);
        Event::assertDispatched(Verified::class, fn (Verified $event) => $event->user->is($user));
    }

    public function test_an_unknown_address_gets_the_same_answer_as_a_bad_token(): void
    {
        $user = $this->user();

        $unknown = $this->from('/reset-password')->post('/reset-password', $this->payload($user, [
            'email' => 'nobody@example.com',
        ]));
        $badToken = $this->from('/reset-password')->post('/reset-password', $this->payload($user, [
            'token' => Str::random(64),
        ]));

        $unknown->assertSessionHasErrors(['email' => __('passwords.token')]);
        $badToken->assertSessionHasErrors(['email' => __('passwords.token')]);
        $this->assertGuest();
        $this->assertTrue(Hash::check('the-old-password', $user->fresh()->password));
    }

    public function test_live_validation_does_not_say_whether_an_address_is_registered(): void
    {
        $this->user(['email' => 'known@example.com']);

        foreach (['known@example.com', 'nobody@example.com'] as $email) {
            $this->withHeaders(['Precognition' => 'true', 'Precognition-Validate-Only' => 'email'])
                ->postJson('/reset-password', ['email' => $email])
                ->assertNoContent();
        }
    }

    public function test_a_reset_ends_every_session_the_account_held(): void
    {
        config(['session.driver' => 'database']);
        $user = $this->user();
        $stranger = User::factory()->create();
        $this->sessionRow('laptop', $user->id);
        $this->sessionRow('phone', $user->id);
        $this->sessionRow('strangers-tablet', $stranger->id);

        $this->post('/reset-password', $this->payload($user))->assertRedirect(config('fortify.home'));

        $this->assertDatabaseMissing('sessions', ['id' => 'laptop']);
        $this->assertDatabaseMissing('sessions', ['id' => 'phone']);
        $this->assertDatabaseHas('sessions', ['id' => 'strangers-tablet', 'user_id' => $stranger->id]);
        $this->assertAuthenticatedAs($user); // the one new session is the reset's own sign-in
    }

    public function test_a_reset_turns_away_every_remember_me_cookie(): void
    {
        $user = $this->user(['remember_token' => 'the-old-remember-token']);

        $this->post('/reset-password', $this->payload($user));

        $this->assertNotSame('the-old-remember-token', $user->fresh()->remember_token);
    }
}
