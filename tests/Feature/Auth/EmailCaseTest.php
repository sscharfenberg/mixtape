<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Notifications\ForgotUsernameNotification;
use App\Notifications\PasswordResetLinkNotification;
use App\Notifications\VerifyEmailNotification;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

/**
 * E-MAIL ADDRESSES ARE STORED AND LOOKED UP LOWER-CASED, at every door.
 *
 * Every lookup behind the guest forms is an exact match, and the unique index on `users.email`
 * is case-sensitive on Postgres. So one door that stores `Ada@Example.com` as typed breaks the
 * others silently: the forgot-password form finds nobody and, answering the same either way by
 * design, never says so — and a second account can claim the same mailbox in different case.
 * Registration has always folded the address; this file holds the profile form and the three
 * guest forms to the same rule, and checks the migration that folds rows stored before it.
 */
class EmailCaseTest extends TestCase
{
    use RefreshDatabase;

    /** Run the folding migration's `up()` against the current database. */
    private function fold(): void
    {
        $migration = require database_path('migrations/2026_12_05_100000_lowercase_user_emails.php');
        $migration->up();
    }

    /** Insert a user row as-is, bypassing every fold the app now applies on the way in. */
    private function rawUser(string $email): string
    {
        $user = User::factory()->create();
        DB::table('users')->where('id', $user->id)->update(['email' => $email]);

        return $user->id;
    }

    public function test_the_profile_form_stores_the_address_lower_cased(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'ada@example.com']);

        $this->actingAs($user)->put('/user/profile-information', [
            'name' => $user->name,
            'email' => 'Ada.New@Example.COM',
        ])->assertSessionHasNoErrors();

        $this->assertSame('ada.new@example.com', $user->fresh()->email);
    }

    public function test_the_profile_form_refuses_another_accounts_address_in_different_case(): void
    {
        User::factory()->create(['email' => 'taken@example.com']);
        $user = User::factory()->create(['email' => 'mine@example.com']);

        $this->actingAs($user)->put('/user/profile-information', [
            'name' => $user->name,
            'email' => 'Taken@Example.com',
        ])->assertSessionHasErrors('email');

        $this->assertSame('mine@example.com', $user->fresh()->email);
    }

    public function test_the_profile_form_does_not_count_a_change_of_case_as_a_new_address(): void
    {
        // Same mailbox, so verification stays and no confirmation mail goes out.
        Notification::fake();
        $user = User::factory()->create(['email' => 'ada@example.com']);

        $this->actingAs($user)->put('/user/profile-information', [
            'name' => $user->name,
            'email' => 'ADA@example.com',
        ])->assertSessionHasNoErrors();

        $this->assertNotNull($user->fresh()->email_verified_at);
        Notification::assertNothingSent();
    }

    public function test_forgot_password_finds_the_account_whatever_the_case(): void
    {
        Notification::fake();
        $user = User::factory()->create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);

        $this->post('/forgot', ['type' => 'password', 'name' => 'Ada Lovelace', 'email' => 'Ada@Example.com'])
            ->assertRedirect('/');

        Notification::assertSentTo($user, PasswordResetLinkNotification::class);
    }

    public function test_forgot_username_finds_the_account_whatever_the_case(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'ada@example.com']);

        $this->post('/forgot', ['type' => 'name', 'email' => 'ADA@EXAMPLE.COM'])->assertRedirect('/');

        Notification::assertSentTo($user, ForgotUsernameNotification::class);
    }

    public function test_resend_verification_finds_the_account_whatever_the_case(): void
    {
        Notification::fake();
        $user = User::factory()->unverified()->create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);

        $this->post('/resend-verification', ['name' => 'Ada Lovelace', 'email' => 'Ada@Example.com'])
            ->assertRedirect('/');

        Notification::assertSentTo($user, VerifyEmailNotification::class);
    }

    public function test_a_reset_finds_the_account_whatever_the_case(): void
    {
        $user = User::factory()->create(['email' => 'ada@example.com', 'password' => Hash::make('the-old-password')]);

        $this->post('/reset-password', [
            'token' => Password::broker(config('fortify.passwords'))->createToken($user),
            'email' => 'Ada@Example.com',
            'password' => 'Str0ng-New-Passphrase!42',
            'password_confirmation' => 'Str0ng-New-Passphrase!42',
        ])->assertSessionHasNoErrors();

        $this->assertFalse(Hash::check('the-old-password', $user->fresh()->password));
    }

    public function test_the_migration_folds_a_mixed_case_address(): void
    {
        $id = $this->rawUser('Ada@Example.COM');

        $this->fold();

        $this->assertSame('ada@example.com', DB::table('users')->where('id', $id)->value('email'));
    }

    public function test_the_migration_leaves_both_halves_of_a_case_twin_alone(): void
    {
        // Folding either would collide with the unique index — and with each other: two accounts
        // claiming one mailbox is for a person to resolve, so neither row moves.
        $lower = $this->rawUser('ada@example.com');
        $mixed = $this->rawUser('Ada@Example.com');
        $upper = $this->rawUser('ADA@EXAMPLE.COM');
        $alone = $this->rawUser('Grace@Example.com');

        $this->fold();

        $this->assertSame('ada@example.com', DB::table('users')->where('id', $lower)->value('email'));
        $this->assertSame('Ada@Example.com', DB::table('users')->where('id', $mixed)->value('email'));
        $this->assertSame('ADA@EXAMPLE.COM', DB::table('users')->where('id', $upper)->value('email'));
        $this->assertSame('grace@example.com', DB::table('users')->where('id', $alone)->value('email'));
    }

    public function test_the_migration_reports_a_failure_instead_of_throwing(): void
    {
        /*
         * A THROWING MIGRATION LEAVES THE DEPLOY IN MAINTENANCE, on an instance with real accounts,
         * for a change that is only tidying. A trigger makes the update fail here; the migration
         * must report it, leave the rows as they were and return normally. The savepoint's half —
         * that Postgres keeps taking statements in a transaction that saw the error — is not
         * something sqlite can show, since sqlite has no aborted-transaction state to escape.
         */
        Exceptions::fake();
        $id = $this->rawUser('Ada@Example.COM');
        DB::statement("CREATE TRIGGER refuse_fold BEFORE UPDATE ON users BEGIN SELECT RAISE(ABORT, 'refused'); END");

        $this->fold();

        Exceptions::assertReported(fn (QueryException $e) => str_contains($e->getMessage(), 'refused'));
        $this->assertSame('Ada@Example.COM', DB::table('users')->where('id', $id)->value('email'));
        $this->assertSame(1, DB::table('users')->where('id', $id)->count());
    }
}
