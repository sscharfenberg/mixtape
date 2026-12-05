<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Give an account a role — `php artisan app:role <name> <admin|user>`.
 *
 * THE ONLY WAY AN ACCOUNT BECOMES AN ADMIN, and that is the point of it living at the shell: an
 * admin may mint invites, which creates accounts, so the right to do that is granted by whoever
 * can already run artisan on the box rather than by any web request. No page offers it, so no
 * stolen session can promote itself or anybody else.
 *
 * Accounts are named by `users.name`, the login name, because that is what the operator knows
 * them by — the same lookup the login form makes. The column's ICU collation makes it
 * case-insensitive on Postgres, so `oma` finds `Oma`.
 */
class SetUserRole extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:role
                            {name : The account\'s login name}
                            {role : admin or user}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Make an account an admin (may mint invites) or a user';

    /**
     * Look the account up, set its role, and say what changed.
     *
     * Refuses an unknown role or account with a non-zero exit rather than guessing, so a typo in
     * a provisioning script fails loudly instead of leaving somebody with the wrong rights.
     * Setting the role an account already has is a success that says so — the end state is what
     * was asked for.
     */
    public function handle(): int
    {
        $role = UserRole::tryFrom(strtolower((string) $this->argument('role')));

        if ($role === null) {
            $this->error(__('role.invalid', ['roles' => implode(', ', array_column(UserRole::cases(), 'value'))]));

            return self::FAILURE;
        }

        $user = User::query()->where('name', (string) $this->argument('name'))->first();

        if ($user === null) {
            $this->error(__('role.unknown_user', ['name' => $this->argument('name')]));

            return self::FAILURE;
        }

        if ($user->role === $role) {
            $this->info(__('role.unchanged', ['name' => $user->name, 'role' => $role->value]));

            return self::SUCCESS;
        }

        $user->forceFill(['role' => $role])->save();

        $this->info(__('role.changed', ['name' => $user->name, 'role' => $role->value]));

        // Taking the role away does not take back what it handed out: invites already sent keep
        // working until they expire. Say so, with the count, so an operator demoting somebody to
        // STOP them inviting knows there is something left to withdraw — and where.
        $outstanding = $role->canInvite() ? 0 : $user->invites()->where('valid_until', '>', now())->count();
        if ($outstanding > 0) {
            $this->warn(trans_choice('role.outstanding', $outstanding, ['count' => $outstanding, 'name' => $user->name]));
        }

        return self::SUCCESS;
    }
}
