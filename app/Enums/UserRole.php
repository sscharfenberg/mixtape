<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What an account may do beyond listening — stored on `users.role`, cast by the User model.
 *
 * TWO ROLES, and the difference between them is exactly one capability: an ADMIN may mint
 * invites, which is how anybody else gets an account on this instance (docs/architecture.md →
 * *Access model*). Everything a listener can do — the library, playlists, shares, history — is
 * the same for both, because the audience is family and friends and none of it is somebody
 * else's to grant.
 *
 * A STRING COLUMN RATHER THAN A DATABASE ENUM, so a third role is a new case here and not a
 * migration rewriting a CHECK constraint. Every new account is a `User`: the column defaults to
 * it, and the only way to make an admin is `php artisan app:role`, run by whoever operates the
 * box — never a web request, so no account can promote itself.
 */
enum UserRole: string
{
    case Admin = 'admin';
    case User = 'user';

    /** Whether this role may mint registration invites — the one thing an admin adds. */
    public function canInvite(): bool
    {
        return $this === self::Admin;
    }
}
