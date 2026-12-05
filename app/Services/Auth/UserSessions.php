<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Ends an account's signed-in sessions on other devices — what a password change and a password
 * reset do, so a session opened with the old password does not outlive it.
 *
 * ROWS, BECAUSE THE SESSION DRIVER IS `database`. A session row carries the `user_id` of whoever
 * is signed in on it, so "every session this account holds" is one indexed delete, and a deleted
 * row is a signed-out device on its next request. No other driver keeps sessions findable by
 * account, so under any other driver this does nothing at all rather than guessing.
 *
 * A REMEMBER-ME COOKIE OUTLIVES ITS ROW, which is why neither caller relies on this alone: a
 * device holding one signs itself straight back in from the cookie. Both callers rotate
 * `users.remember_token` in the same breath, which is what turns every such cookie away.
 */
final class UserSessions
{
    /** End every session the account holds — a reset, where the requesting session is a guest's. */
    public static function endAll(User $user): void
    {
        self::of($user)?->delete();
    }

    /**
     * End every session the account holds except `$keep` — a password change, made from a session
     * that has just proved the current password and has no reason to be signed out for it.
     */
    public static function endOthers(User $user, string $keep): void
    {
        self::of($user)?->where('id', '!=', $keep)->delete();
    }

    /**
     * The account's session rows, or null where sessions are not rows at all.
     *
     * Reads the same connection and table the database session handler writes to, so this can
     * never be looking at a different store than the one deciding who is signed in.
     */
    private static function of(User $user): ?Builder
    {
        if (config('session.driver') !== 'database') {
            return null;
        }

        return DB::connection(config('session.connection'))
            ->table(config('session.table', 'sessions'))
            ->where('user_id', $user->getAuthIdentifier());
    }
}
