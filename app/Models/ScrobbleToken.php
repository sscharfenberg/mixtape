<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * One device's key to the scrobble endpoint (docs/scrobbling.md) — what a scrobbler app such as
 * Pano Scrobbler sends as `Authorization: Token …` with every listen it reports.
 *
 * ONE PER DEVICE, named by the reader, so a lost phone is revoked on its own and the others keep
 * scrobbling. The plaintext is never stored, only its SHA-256 (`token_hash`): it is shown once, at
 * minting, the way an invite's code is, so a database dump holds no working credential.
 *
 * WHAT A TOKEN CAN DO IS NARROW ON PURPOSE: record listens for its owner, and tell the app whose
 * account it is. It reads no library, opens no page and signs nobody in — which is why minting one
 * asks for no password confirmation and sends no mail, unlike a passkey, which IS a way in.
 */
#[Fillable(['user_id', 'name', 'token_hash'])]
#[Hidden(['token_hash'])]
class ScrobbleToken extends Model
{
    use HasUuids;

    /** How many devices one account may connect — enough for a household's gadgets, and a bound on a stolen session. */
    public const int MAX_PER_USER = 10;

    /**
     * The prefix every token starts with.
     *
     * Not a secret and not checked: it makes a pasted token recognisable as THIS app's when it
     * turns up in a chat or a clipboard, and lets a secret scanner tell it from noise.
     */
    public const string PREFIX = 'mtsc_';

    /**
     * The address a reader types into the scrobbler app — the app appends `/1/…` itself.
     *
     * Built from `APP_URL`, never from the request's host: a POST that meets the old domain's 301
     * arrives as a GET and every listen is lost, so the one address handed out is the canonical one.
     */
    public static function endpoint(): string
    {
        return rtrim((string) config('app.url'), '/').'/api/listenbrainz';
    }

    /**
     * Hash a plaintext token into the value stored in `token_hash`.
     *
     * SHA-256 rather than bcrypt, the invite code's reasoning: the token is 40 random characters,
     * so there is nothing for a slow hash to protect, and the lookup must be one indexed equality.
     */
    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Mint a token for this reader's device and return it with the ONE copy of its plaintext.
     *
     * Returned rather than stored for the invite's reason: once the dashboard has shown it, it is
     * gone, and only the hash remains to compare against.
     *
     * THE CEILING IS CHECKED AGAIN HERE, under a lock on the owner's row. StoreScrobbleTokenRequest
     * is where a reader meets it, but a count read there and a row written here are two moments,
     * and ten requests sent at once at nine devices would each count nine. The lock makes the
     * second look wait for the first write; the refusal is the request's own message on the same
     * field, so the dialog shows it the same way.
     *
     * @return array{token: ScrobbleToken, plaintext: string}
     *
     * @throws ValidationException when the owner already has {@see MAX_PER_USER} devices
     */
    public static function mint(User $owner, string $name): array
    {
        return DB::transaction(function () use ($owner, $name): array {
            User::query()->whereKey($owner->id)->lockForUpdate()->first();

            if (self::query()->where('user_id', $owner->id)->count() >= self::MAX_PER_USER) {
                throw ValidationException::withMessages([
                    'name' => __('validation.scrobble_token_limit', ['max' => self::MAX_PER_USER]),
                ]);
            }

            $plaintext = self::PREFIX.Str::random(40);

            $token = self::query()->create([
                'user_id' => $owner->id,
                'name' => $name,
                'token_hash' => self::hashToken($plaintext),
            ]);

            return ['token' => $token, 'plaintext' => $plaintext];
        });
    }

    /**
     * The token a plaintext names, with its owner, or null for one that names nothing.
     *
     * An empty string is answered before the database is asked: it can never be a token, and
     * hashing it would only look up the one hash nobody minted.
     */
    public static function findByPlaintext(string $plaintext): ?self
    {
        if ($plaintext === '') {
            return null;
        }

        return self::query()
            ->with('user')
            ->where('token_hash', self::hashToken($plaintext))
            ->first();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
            'matched_count' => 'integer',
            'unmatched_count' => 'integer',
        ];
    }

    /** The account whose history this device writes to. @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
