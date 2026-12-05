<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A two-factor secret and its recovery codes never leave the model by accident.
 *
 * They are hidden, so no serialised user — an Inertia prop, a JSON answer, a log context — can
 * carry them however one comes to be made; and they are not fillable, so no mass assignment of
 * request input can set or clear a second factor. Fortify writes them with forceFill(), which
 * neither rule touches.
 */
class TwoFactorSecretsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_serialised_user_carries_no_secret_or_recovery_code(): void
    {
        $user = User::factory()->create();
        $user->forceFill([
            'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'),
            'two_factor_recovery_codes' => encrypt(json_encode(['aaaa-bbbb'])),
            'two_factor_confirmed_at' => now(),
        ])->save();

        $serialised = $user->fresh()->toArray();

        $this->assertArrayNotHasKey('two_factor_secret', $serialised);
        $this->assertArrayNotHasKey('two_factor_recovery_codes', $serialised);
        $this->assertArrayNotHasKey('password', $serialised);
        $this->assertArrayNotHasKey('remember_token', $serialised);
    }

    public function test_mass_assignment_cannot_set_a_second_factor(): void
    {
        $user = (new User)->fill([
            'name' => 'Ada Lovelace',
            'two_factor_secret' => 'planted',
            'two_factor_recovery_codes' => 'planted',
            'two_factor_confirmed_at' => now(),
        ]);

        $this->assertSame('Ada Lovelace', $user->name);
        $this->assertNull($user->two_factor_secret);
        $this->assertNull($user->two_factor_recovery_codes);
        $this->assertNull($user->two_factor_confirmed_at);
    }
}
