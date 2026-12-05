<?php

namespace Tests\Feature\Auth;

use App\Models\Invite;
use App\Models\User;
use App\Notifications\VerifyEmailNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Invite-only registration (Fortify registration feature + explicit routes in
 * routes/web.auth.php). Onboarding requires a valid one-time invite: the GET
 * view rejects bad codes, and POST /register (App\Actions\Fortify\CreateNewUser)
 * validates + consumes the invite atomically. Tests run on the isolated sqlite
 * :memory: connection and never reach the real Postgres, so they avoid
 * asserting the Postgres-only case-insensitive `name` collation.
 */
class RegisterTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Mint an invite and return its plaintext code plus the model.
     *
     * @return array{0: string, 1: Invite}
     */
    private function invite(array $overrides = []): array
    {
        $code = Str::random(40);

        $invite = Invite::create(array_merge([
            'token' => Invite::hashCode($code),
            'valid_until' => now()->addDays(7),
        ], $overrides));

        return [$code, $invite];
    }

    /** A valid credentials payload for POST /register, minus the invite code. */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'New Friend',
            'email' => 'friend@example.com',
            'password' => 'super-secret-1',
            'password_confirmation' => 'super-secret-1',
        ], $overrides);
    }

    public function test_register_page_renders_with_a_valid_code(): void
    {
        [$code] = $this->invite();

        $this->get('/register?code='.$code)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Auth/RegisterPage')
                ->where('code', $code)
            );
    }

    public function test_register_page_rejects_a_missing_code(): void
    {
        $this->get('/register')->assertRedirect('/login');
    }

    public function test_register_page_rejects_an_unknown_code(): void
    {
        $this->get('/register?code='.Str::random(40))->assertRedirect('/login');
    }

    public function test_register_page_rejects_an_expired_code(): void
    {
        [$code] = $this->invite(['valid_until' => now()->subDay()]);

        $this->get('/register?code='.$code)->assertRedirect('/login');
    }

    public function test_a_valid_invite_creates_an_unverified_user_and_sends_verification(): void
    {
        Notification::fake();
        [$code, $invite] = $this->invite();

        $response = $this->post('/register', $this->payload([
            'email' => 'Friend@Example.COM', // stored lower-cased
            'code' => $code,
        ]));

        // Email verification is on, so the new (unverified) user is logged
        // straight back out and sent to the landing page with a success toast.
        $response->assertRedirect('/');
        $response->assertSessionHas('type', 'success');
        $this->assertGuest();

        $user = User::where('name', 'New Friend')->first();
        $this->assertNotNull($user);
        $this->assertSame('friend@example.com', $user->email);
        $this->assertNull($user->email_verified_at); // unverified until they click the link

        Notification::assertSentTo($user, VerifyEmailNotification::class);

        // single-use: the invite row is gone.
        $this->assertDatabaseMissing('invites', ['id' => $invite->id]);
    }

    public function test_registration_fails_with_an_expired_invite(): void
    {
        [$code, $invite] = $this->invite(['valid_until' => now()->subDay()]);

        $response = $this->from('/login')->post('/register', $this->payload(['code' => $code]));

        $response->assertSessionHasErrors('code');
        $this->assertGuest();
        $this->assertDatabaseHas('invites', ['id' => $invite->id]); // not consumed
        $this->assertDatabaseMissing('users', ['name' => 'New Friend']);
    }

    public function test_registration_fails_without_a_code(): void
    {
        $response = $this->post('/register', $this->payload());

        $response->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_registration_validates_required_fields(): void
    {
        [$code] = $this->invite();

        $response = $this->post('/register', [
            'name' => '',
            'email' => 'not-an-email',
            'password' => 'x',
            'password_confirmation' => 'y',
            'code' => $code,
        ]);

        $response->assertSessionHasErrors(['name', 'email', 'password']);
        $this->assertGuest();
    }

    public function test_registration_rejects_a_duplicate_name(): void
    {
        User::factory()->create(['name' => 'Ada Lovelace']);
        [$code] = $this->invite();

        $response = $this->post('/register', $this->payload([
            'name' => 'Ada Lovelace',
            'email' => 'ada2@example.com',
            'code' => $code,
        ]));

        $response->assertSessionHasErrors('name');
        $this->assertGuest();
    }

    public function test_registration_rejects_a_weak_password(): void
    {
        [$code, $invite] = $this->invite();

        $response = $this->from('/login')->post('/register', $this->payload([
            'password' => 'password', // zxcvbn score 0
            'password_confirmation' => 'password',
            'code' => $code,
        ]));

        $response->assertSessionHasErrors('password');
        $this->assertGuest();
        $this->assertDatabaseHas('invites', ['id' => $invite->id]); // not consumed
        $this->assertDatabaseMissing('users', ['name' => 'New Friend']);
    }

    public function test_precognition_validates_a_single_field_without_creating_a_user(): void
    {
        [$code, $invite] = $this->invite();

        // A precognitive request validating only 'name' passes (204) and runs
        // nothing else — no user is created and the invite is left untouched.
        $this->withHeaders([
            'Precognition' => 'true',
            'Precognition-Validate-Only' => 'name',
        ])->postJson('/register', $this->payload(['code' => $code]))
            ->assertNoContent();

        $this->assertDatabaseMissing('users', ['name' => 'New Friend']);
        $this->assertDatabaseHas('invites', ['id' => $invite->id]);
    }

    public function test_precognition_reports_a_weak_password(): void
    {
        [$code] = $this->invite();

        $this->withHeaders([
            'Precognition' => 'true',
            'Precognition-Validate-Only' => 'password',
        ])->postJson('/register', $this->payload([
            'password' => 'password',
            'password_confirmation' => 'password',
            'code' => $code,
        ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');

        $this->assertDatabaseMissing('users', ['name' => 'New Friend']);
    }

    /**
     * Probes of `name` and `email` that should come back taken — without any live invite.
     *
     * @return array<string, array{0: string, 1: array<string, string>}>
     */
    public static function probesWithoutAnInvite(): array
    {
        return [
            'name, no code' => ['name', ['name' => 'Ada Lovelace']],
            'name, unknown code' => ['name', ['name' => 'Ada Lovelace', 'code' => 'no-such-invite']],
            'email, no code' => ['email', ['email' => 'ada@example.com']],
            'email, unknown code' => ['email', ['email' => 'ada@example.com', 'code' => 'no-such-invite']],
        ];
    }

    #[DataProvider('probesWithoutAnInvite')]
    public function test_live_validation_without_an_invite_does_not_say_what_is_taken(string $field, array $payload): void
    {
        /*
         * AN ENUMERATION ORACLE FOR STRANGERS. `unique:users` answers 422 "taken" against 204
         * "free", one field at a time, so without the invite gate in front of it anybody could
         * list the instance's usernames and addresses. The refusal must name the code and only
         * the code.
         */
        User::factory()->create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);

        $this->withHeaders([
            'Precognition' => 'true',
            'Precognition-Validate-Only' => $field,
        ])->postJson('/register', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('code')
            ->assertJsonMissingValidationErrors($field);
    }

    public function test_live_validation_without_an_invite_answers_alike_for_a_free_name(): void
    {
        // Taken or free, a stranger gets the same refusal — there is no difference left to read.
        $this->withHeaders([
            'Precognition' => 'true',
            'Precognition-Validate-Only' => 'name',
        ])->postJson('/register', ['name' => 'Nobody Yet'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('code')
            ->assertJsonMissingValidationErrors('name');
    }

    public function test_an_invitee_still_learns_live_that_a_name_is_taken(): void
    {
        // The register page posts its code as a hidden input, so a real invitee's live
        // validation carries it and reaches the uniqueness check as before.
        User::factory()->create(['name' => 'Ada Lovelace']);
        [$code] = $this->invite();

        $this->withHeaders([
            'Precognition' => 'true',
            'Precognition-Validate-Only' => 'name',
        ])->postJson('/register', ['name' => 'Ada Lovelace', 'code' => $code])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name')
            ->assertJsonMissingValidationErrors('code');
    }

    public function test_a_submit_without_an_invite_reports_the_code_alone(): void
    {
        User::factory()->create(['name' => 'Ada Lovelace']);

        $this->post('/register', $this->payload(['name' => 'Ada Lovelace']))
            ->assertSessionHasErrors('code')
            ->assertSessionDoesntHaveErrors(['name', 'email', 'password']);

        $this->assertGuest();
    }
}
