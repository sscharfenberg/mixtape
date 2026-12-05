<?php

namespace Tests\Feature\Auth;

use App\Models\Invite;
use App\Models\User;
use App\Rules\PasswordEntropy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Mockery\MockInterface;
use Tests\TestCase;
use ZxcvbnPhp\Zxcvbn;

/**
 * THE PASSWORD CAP IS A DENIAL-OF-SERVICE GUARD. zxcvbn is super-linear in the length of what it
 * scores — measured: 255 characters take about half a second, 1,000 about twenty-five — and
 * PasswordEntropy runs on `/register` and `/reset-password` for guests, live validation
 * included. A 1,000-character password must therefore be refused WITHOUT being scored, on every
 * form that sets a password, and refused with the length message rather than a strength one.
 *
 * "Without being scored" is asserted by binding a zxcvbn that fails the test if it is asked
 * anything: a wall-clock bound would only say the machine was fast that day.
 */
class PasswordLengthCapTest extends TestCase
{
    use RefreshDatabase;

    /** A password far past the cap, of the kind that took twenty-five seconds to score. */
    private const TOO_LONG = 1000;

    /** Bind a zxcvbn that fails the test if PasswordEntropy asks it anything. */
    private function forbidScoring(): void
    {
        $this->mock(Zxcvbn::class, fn (MockInterface $mock) => $mock->shouldNotReceive('passwordStrength'));
    }

    /**
     * The line an over-long password is refused with, in the language now active.
     *
     * Read AFTER the request: ConfigureLocale picks the language per request (the account's
     * choice, else the browser's), and the app keeps that locale once the request is over — so
     * an assertion chained onto the request compares against the very language it answered in.
     */
    private function maxMessage(): string
    {
        return trans('validation.max.string', [
            'attribute' => trans('validation.attributes.password'),
            'max' => PasswordEntropy::MAX_LENGTH,
        ]);
    }

    /** A long password the forms would accept but for its length. */
    private function longPassword(): string
    {
        return Str::random(self::TOO_LONG);
    }

    public function test_the_rule_refuses_a_password_past_the_cap_without_scoring_it(): void
    {
        $this->forbidScoring();

        $validator = Validator::make(
            ['password' => $this->longPassword()],
            ['password' => [new PasswordEntropy]],
        );

        $this->assertTrue($validator->fails());
        $this->assertSame([$this->maxMessage()], $validator->errors()->get('password'));
    }

    public function test_the_rule_still_scores_a_password_at_the_cap(): void
    {
        // The boundary belongs to the scored side: exactly MAX_LENGTH is a password, not an attack.
        $this->mock(Zxcvbn::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('passwordStrength')->once()->andReturn(['score' => 4]));

        $validator = Validator::make(
            ['password' => Str::random(PasswordEntropy::MAX_LENGTH)],
            ['password' => [new PasswordEntropy]],
        );

        $this->assertFalse($validator->fails());
    }

    public function test_the_default_password_rule_carries_the_same_cap(): void
    {
        $rules = iterator_to_array(PasswordRule::default());

        $this->assertContains('max:'.PasswordEntropy::MAX_LENGTH, $rules);
        $this->assertContains('min:8', $rules);
    }

    public function test_registration_refuses_a_password_past_the_cap_without_scoring_it(): void
    {
        $this->forbidScoring();
        $code = Str::random(40);
        Invite::create(['token' => Invite::hashCode($code), 'valid_until' => now()->addDay()]);
        $password = $this->longPassword();

        $this->post('/register', [
            'name' => 'New Friend',
            'email' => 'friend@example.com',
            'password' => $password,
            'password_confirmation' => $password,
            'code' => $code,
        ])->assertSessionHasErrors(['password' => $this->maxMessage()]);

        $this->assertSame([$this->maxMessage()], session('errors')->get('password'));
        $this->assertDatabaseMissing('users', ['name' => 'New Friend']);
    }

    public function test_live_validation_on_registration_refuses_it_too(): void
    {
        $this->forbidScoring();
        $code = Str::random(40);
        Invite::create(['token' => Invite::hashCode($code), 'valid_until' => now()->addDay()]);

        $this->withHeaders(['Precognition' => 'true', 'Precognition-Validate-Only' => 'password'])
            ->postJson('/register', ['password' => $this->longPassword(), 'code' => $code])
            ->assertStatus(422)
            ->assertJsonPath('errors.password', [$this->maxMessage()]);
    }

    public function test_registration_scores_nothing_without_a_live_invite(): void
    {
        // The invite is checked first, so a stranger cannot reach the scoring at any length.
        $this->forbidScoring();

        $this->withHeaders(['Precognition' => 'true', 'Precognition-Validate-Only' => 'password'])
            ->postJson('/register', ['password' => Str::random(PasswordEntropy::MAX_LENGTH), 'code' => 'no-such-invite'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('code')
            ->assertJsonMissingValidationErrors('password');
    }

    public function test_a_reset_refuses_a_password_past_the_cap_without_scoring_it(): void
    {
        $this->forbidScoring();
        $user = User::factory()->create(['password' => Hash::make('the-old-password')]);
        $password = $this->longPassword();

        $this->from('/reset-password')->post('/reset-password', [
            'token' => Password::broker(config('fortify.passwords'))->createToken($user),
            'email' => $user->email,
            'password' => $password,
            'password_confirmation' => $password,
        ])->assertSessionHasErrors(['password' => $this->maxMessage()]);

        $this->assertTrue(Hash::check('the-old-password', $user->fresh()->password));
    }

    public function test_live_validation_on_a_reset_refuses_it_too(): void
    {
        // Any token at all reaches the rules — which is why the cap has to hold here.
        $this->forbidScoring();

        $this->withHeaders(['Precognition' => 'true', 'Precognition-Validate-Only' => 'password'])
            ->postJson('/reset-password', ['token' => 'anything', 'password' => $this->longPassword()])
            ->assertStatus(422)
            ->assertJsonPath('errors.password', [$this->maxMessage()]);
    }

    public function test_a_password_change_refuses_a_password_past_the_cap_without_scoring_it(): void
    {
        $this->forbidScoring();
        $user = User::factory()->create(['password' => Hash::make('the-old-password')]);
        $password = $this->longPassword();

        $this->actingAs($user)->put('/user/password', [
            'current_password' => 'the-old-password',
            'password' => $password,
            'password_confirmation' => $password,
        ])->assertSessionHasErrors(['password' => $this->maxMessage()]);

        $this->assertTrue(Hash::check('the-old-password', $user->fresh()->password));
    }
}
