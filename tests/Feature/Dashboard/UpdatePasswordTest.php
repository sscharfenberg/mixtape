<?php

namespace Tests\Feature\Dashboard;

use App\Models\User;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The dashboard's "change password" section (PUT /user/password, Fortify's
 * own PasswordController deferring to App\Actions\Fortify\UpdateUserPassword).
 * Same zxcvbn entropy gate as registration / reset (App\Rules\PasswordEntropy).
 *
 * A changed password signs out every OTHER device — rows and remember-me cookies both — and
 * keeps the one making the change, remember-me included. Each test makes ONE request to the
 * route: Fortify binds the action as a singleton holding the request it was built with, so a
 * second request in the same test would be validated against the first one's input.
 */
class UpdatePasswordTest extends TestCase
{
    use RefreshDatabase;

    /** A valid payload for PUT /user/password, minus current_password. */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'current_password' => 'password', // matches UserFactory's default hashed password
            'password' => 'super-secret-1',
            'password_confirmation' => 'super-secret-1',
        ], $overrides);
    }

    public function test_guests_are_redirected_to_login(): void
    {
        $this->put('/user/password', $this->payload())->assertRedirect('/login');
    }

    public function test_authenticated_user_can_update_their_password(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->put('/user/password', $this->payload())
            ->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check('super-secret-1', $user->fresh()->password));

        // Custom PasswordUpdateResponse (App\Http\Responses) — a toast, not
        // Fortify's default bare `status` session key.
        $response->assertSessionHas('type', 'success');
        $response->assertSessionHas('message');
    }

    public function test_rejects_an_incorrect_current_password(): void
    {
        $user = User::factory()->create();
        $originalHash = $user->password;

        $this->actingAs($user)->put('/user/password', $this->payload([
            'current_password' => 'wrong-password',
        ]))->assertSessionHasErrors('current_password');

        $this->assertSame($originalHash, $user->fresh()->password);
    }

    public function test_rejects_a_weak_new_password(): void
    {
        $user = User::factory()->create();
        $originalHash = $user->password;

        $this->actingAs($user)->put('/user/password', $this->payload([
            'password' => 'password', // zxcvbn score 0
            'password_confirmation' => 'password',
        ]))->assertSessionHasErrors('password');

        $this->assertSame($originalHash, $user->fresh()->password);
    }

    public function test_rejects_a_mismatched_confirmation(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->put('/user/password', $this->payload([
            'password_confirmation' => 'something-else-1',
        ]))->assertSessionHasErrors('password_confirmation');
    }

    public function test_validates_required_fields(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->put('/user/password', [
            'current_password' => '',
            'password' => '',
            'password_confirmation' => '',
        ])->assertSessionHasErrors(['current_password', 'password']);
    }

    public function test_precognition_validates_only_the_field_being_checked(): void
    {
        $user = User::factory()->create();

        // Only 'current_password' is under test — 'password'/'password_confirmation'
        // are deliberately left blank and must NOT be reported, or the live
        // field-by-field validation would flag every field as the user types.
        $this->actingAs($user)->withHeaders([
            'Precognition' => 'true',
            'Precognition-Validate-Only' => 'current_password',
        ])->putJson('/user/password', [
            'current_password' => 'password', // matches UserFactory's default
            'password' => '',
            'password_confirmation' => '',
        ])->assertNoContent();

        $this->assertTrue(Hash::check('password', $user->fresh()->password)); // unchanged
    }

    public function test_precognition_reports_an_error_only_for_the_field_being_checked(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->withHeaders([
            'Precognition' => 'true',
            'Precognition-Validate-Only' => 'password',
        ])->putJson('/user/password', [
            'current_password' => 'wrong-password',
            'password' => 'password', // zxcvbn score 0
            'password_confirmation' => '',
        ])->assertStatus(422)
            ->assertJsonValidationErrors('password')
            ->assertJsonMissingValidationErrors(['current_password', 'password_confirmation']);
    }

    public function test_live_validation_never_says_whether_the_current_password_is_right(): void
    {
        /*
         * A PASSWORD ORACLE AT FIVE TIMES THE SAVE'S RATE. Live validation is counted apart, at
         * five times the route's ceiling (App\Http\Middleware\ThrottleRequests), so a
         * `current_password` rule answering on blur would let a hijacked session test guesses far
         * faster than `/confirm-password` permits. Live, the field is checked for presence only;
         * a wrong value is reported by the real save alone (test_rejects_an_incorrect_current_password).
         */
        $user = User::factory()->create();

        $this->actingAs($user)->withHeaders([
            'Precognition' => 'true',
            'Precognition-Validate-Only' => 'current_password',
        ])->putJson('/user/password', [
            'current_password' => 'wrong-password',
            'password' => '',
            'password_confirmation' => '',
        ])->assertNoContent();
    }

    public function test_live_validation_still_asks_for_the_current_password(): void
    {
        // Only the CHECK against the stored hash is left out of live validation; an empty field
        // is still an error the reader can see on blur.
        $user = User::factory()->create();

        $this->actingAs($user)->withHeaders([
            'Precognition' => 'true',
            'Precognition-Validate-Only' => 'current_password',
        ])->putJson('/user/password', [
            'current_password' => '',
        ])->assertStatus(422)
            ->assertJsonValidationErrors('current_password');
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

    /** The name of the web guard's remember-me cookie. */
    private function recallerName(): string
    {
        $guard = Auth::guard('web');
        $this->assertInstanceOf(SessionGuard::class, $guard);

        return $guard->getRecallerName();
    }

    public function test_a_password_change_signs_out_every_other_device_and_keeps_this_one(): void
    {
        config(['session.driver' => 'database']);
        $user = User::factory()->create();
        $stranger = User::factory()->create();
        $current = Str::random(40); // a well-formed session id, so the session keeps it
        $this->sessionRow($current, $user->id);
        $this->sessionRow('laptop', $user->id);
        $this->sessionRow('phone', $user->id);
        $this->sessionRow('strangers-tablet', $stranger->id);

        $this->actingAs($user)
            ->withCookie(config('session.cookie'), $current)
            ->put('/user/password', $this->payload())
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('sessions', ['id' => $current]);
        $this->assertDatabaseMissing('sessions', ['id' => 'laptop']);
        $this->assertDatabaseMissing('sessions', ['id' => 'phone']);
        $this->assertDatabaseHas('sessions', ['id' => 'strangers-tablet']);
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_password_change_turns_away_every_remember_me_cookie(): void
    {
        $user = User::factory()->create(['remember_token' => 'the-old-remember-token']);

        $this->actingAs($user)->put('/user/password', $this->payload())->assertSessionHasNoErrors();

        $this->assertNotSame('the-old-remember-token', $user->fresh()->remember_token);
    }

    public function test_the_device_making_the_change_stays_remembered(): void
    {
        /*
         * Rotating the token turns away THIS device's cookie too, so a reader who ticked "remember
         * me" would be signed out at the end of their session for having changed their password.
         * The change re-issues the cookie for the new token instead.
         */
        $user = User::factory()->create(['remember_token' => 'the-old-remember-token']);

        $response = $this->actingAs($user)
            ->withCookie($this->recallerName(), $user->id.'|the-old-remember-token|whatever')
            ->put('/user/password', $this->payload())
            ->assertSessionHasNoErrors();

        $cookie = $response->getCookie($this->recallerName());
        $this->assertNotNull($cookie, 'No fresh remember-me cookie was issued.');
        $this->assertStringContainsString('|'.$user->fresh()->remember_token.'|', $cookie->getValue());
    }

    public function test_a_device_that_was_not_remembered_is_not_made_so(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->put('/user/password', $this->payload())
            ->assertSessionHasNoErrors()
            ->assertCookieMissing($this->recallerName());
    }
}
