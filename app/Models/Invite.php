<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A one-time, expiring registration invite.
 *
 * Onboarding is invite-only: a user can register only by redeeming a valid
 * invite. The plaintext code is never stored — only its sha256 hash (`token`) —
 * so a database dump reveals no usable codes; the plaintext exists solely in the
 * link handed back at minting, by `php artisan app:invite` or by the dashboard's
 * invites page. Invites are single-use: they are deleted the moment they are
 * redeemed (App\Actions\Fortify\CreateNewUser).
 *
 * `user_id` is the account that minted it, so its dashboard can list it; null for an
 * invite minted at the shell, which belongs to the operator and appears on no dashboard.
 */
#[Fillable(['user_id', 'token', 'note', 'valid_until'])]
class Invite extends Model
{
    use HasUuids;

    /** How long an invite works when nobody says otherwise — the CLI's `--days` default too. */
    public const int LIFETIME_DAYS = 7;

    /**
     * The longest an invite minted from the browser may live.
     *
     * A ceiling only on the web path: an open registration link is the one capability on this
     * instance that creates ACCOUNTS, so a month is plenty for a relative to get round to it, and
     * an admin session cannot leave one lying about for a year. The operator at the shell is
     * trusted with `--days` as they see fit.
     */
    public const int MAX_DAYS = 30;

    /**
     * Hash a plaintext invite code into the value stored in `token`.
     *
     * sha256 (not bcrypt) because the code is already high-entropy random, so a
     * fast digest is safe and — unlike a salted password hash — lets us look a
     * code up by its hash in a single indexed equality query.
     */
    public static function hashCode(string $code): string
    {
        return hash('sha256', $code);
    }

    /**
     * Mint an invite and return it with the ONE copy of its registration link that will exist.
     *
     * Both ways of minting go through here — the console command and the dashboard — so the code's
     * length, the hashing and the link's shape cannot drift between them. The URL is returned
     * rather than stored because it carries the plaintext code: once the caller has shown it, it
     * is gone, which is the property that keeps a database dump from holding usable invites.
     *
     * @return array{invite: Invite, url: string}
     */
    public static function mint(?User $by, ?string $note, int $days): array
    {
        // High-entropy, URL-safe plaintext. Only its sha256 hash is stored.
        $code = Str::random(40);

        $invite = self::query()->create([
            'user_id' => $by?->id,
            'token' => self::hashCode($code),
            'note' => $note,
            'valid_until' => now()->addDays($days),
        ]);

        return ['invite' => $invite, 'url' => route('register', ['code' => $code])];
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'valid_until' => 'datetime',
        ];
    }

    /** The account that minted it; null for one made at the shell. @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Whether the link would still register somebody — the same `>` the redemption checks
     * (CreateNewUser, ValidInvite), so the list never calls an invite live that the register form
     * would refuse.
     */
    public function isLive(): bool
    {
        return $this->valid_until->isFuture();
    }
}
