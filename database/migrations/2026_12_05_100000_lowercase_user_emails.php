<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Fold `users.email` to lower case, so stored addresses match what every form now sends.
 *
 * Registration, the profile form and the guest forms behind password reset and verification all
 * lower-case the address before it is validated, stored or looked up, and those lookups are exact
 * matches. A row stored in mixed case would be found by none of them: its owner could ask for a
 * reset link and never get one.
 *
 * ONLY A ROW WITH NO CASE-INSENSITIVE TWIN IS FOLDED. The unique index on `email` is
 * case-sensitive on Postgres, so `Ada@Example.com` can sit beside `ada@example.com`, or beside
 * `ADA@example.com` — and folding either would collide, failing the whole statement. Such a pair
 * is two accounts claiming one mailbox, which a person has to resolve; this leaves both exactly
 * as they are, which is what they were before.
 *
 * IT NEVER FAILS THE DEPLOY. A migration that throws leaves the deploy half-done with the site in
 * maintenance, on an instance with real accounts, for a change that is only tidying. So the
 * update runs inside its own savepoint, and anything that still goes wrong is rolled back to it
 * and reported rather than thrown: the migration is recorded, the rows are untouched, and the
 * error is in the log. A Postgres transaction that saw an error refuses every later statement, so
 * the savepoint — not the catch alone — is what keeps the migrator's own bookkeeping working.
 */
return new class extends Migration
{
    /** Fold every mixed-case address that has no case-insensitive twin; report, never throw. */
    public function up(): void
    {
        try {
            DB::transaction(function (): void {
                DB::table('users')
                    ->whereRaw('email <> lower(email)')
                    ->whereNotExists(function (Builder $twin): void {
                        $twin->selectRaw('1')
                            ->from('users as twin')
                            ->whereColumn('twin.id', '<>', 'users.id')
                            ->whereRaw('lower(twin.email) = lower(users.email)');
                    })
                    ->update(['email' => DB::raw('lower(email)')]);
            });
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Nothing to undo: the original spelling of an address is not kept anywhere to restore. */
    public function down(): void {}
};
