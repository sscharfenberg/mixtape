<?php

namespace Tests\Feature\Console;

use App\Enums\UserRole;
use App\Models\Invite;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * `php artisan app:role <name> <admin|user>` — the only way an account becomes an admin.
 *
 * The risk it guards is a provisioning typo that leaves somebody with the wrong rights while the
 * command reports success, so every refusal is asserted to exit non-zero and change nothing.
 */
class SetUserRoleCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_promotes_an_account_by_its_login_name_and_demotes_it_again(): void
    {
        $user = User::factory()->create(['name' => 'oma']);

        $this->artisan('app:role', ['name' => 'oma', 'role' => 'admin'])->assertSuccessful();
        $this->assertSame(UserRole::Admin, $user->refresh()->role);
        $this->assertTrue($user->canInvite());

        $this->artisan('app:role', ['name' => 'oma', 'role' => 'USER'])->assertSuccessful();
        $this->assertSame(UserRole::User, $user->refresh()->role);
        $this->assertFalse($user->canInvite());
    }

    public function test_an_unknown_role_or_account_fails_and_changes_nothing(): void
    {
        $user = User::factory()->create(['name' => 'oma']);

        $this->artisan('app:role', ['name' => 'oma', 'role' => 'owner'])->assertFailed();
        $this->artisan('app:role', ['name' => 'nobody', 'role' => 'admin'])->assertFailed();

        $this->assertSame(UserRole::User, $user->refresh()->role);
    }

    public function test_demoting_an_admin_says_how_many_of_their_invites_still_work(): void
    {
        // Taking the role away does not withdraw what it handed out, and an operator demoting
        // somebody to stop them inviting needs to know there is something left.
        $admin = User::factory()->admin()->create(['name' => 'oma']);
        foreach ([3, 5, -1] as $days) {
            Invite::query()->create(['user_id' => $admin->id, 'token' => Invite::hashCode((string) $days), 'valid_until' => now()->addDays($days)]);
        }

        $this->artisan('app:role', ['name' => 'oma', 'role' => 'user'])
            ->expectsOutputToContain(trans_choice('role.outstanding', 2, ['count' => 2, 'name' => 'oma']))
            ->assertSuccessful();

        $this->assertSame(3, Invite::query()->count());
    }

    public function test_the_role_is_not_mass_assignable(): void
    {
        // No request may set it: the shell is the only way to grant the admin role.
        $user = User::factory()->create();
        $user->fill(['role' => 'admin'])->save();

        $this->assertSame(UserRole::User, $user->refresh()->role);
    }
}
