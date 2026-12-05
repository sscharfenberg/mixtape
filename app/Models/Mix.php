<?php

namespace App\Models;

use App\Enums\MixSort;
use Database\Factories\MixFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A mix: a playlist that fills itself from a saved rule set (docs/mixes.md).
 *
 * IT HOLDS THE QUESTION, NOT THE ANSWER. `rules` is the set of conditions its owner chose
 * (App\Enums\MixRule is the whole list of what may be in it), `sort` and `size` decide which
 * of the matching songs it keeps and in what order, and `seed` fixes a random mix's draw until
 * its owner asks for a new one. App\Services\Mixes\MixTracks turns all of that into songs on
 * every request, so a mix follows the library, the ratings and the listening it is about
 * without anything having to keep it up to date.
 *
 * OWNED BY ONE ACCOUNT, and only ever seen by it (and by a guest holding a link). A rule such as
 * "rated four stars or more" or "not played in ninety days" is about the OWNER'S stars and the
 * owner's listening, so a mix is a view of one person's history — which is why, unlike a
 * playlist, it has no collaborators.
 */
#[Fillable(['name', 'description', 'rules', 'sort', 'size', 'seed'])]
class Mix extends Model
{
    /** @use HasFactory<MixFactory> */
    use HasFactory, HasUuids;

    /**
     * The table name, spelled out: the model is singular and English pluralises it with an
     * "es", which the framework's inflector gets right — but a reader grepping for `mixes`
     * should find this line rather than having to trust it.
     */
    protected $table = 'mixes';

    /**
     * The most songs one mix may hold. A mix's songs travel with its page the way a playlist's
     * do (every row is a queue entry), so this bounds that page — and a mix bigger than an
     * evening is a listing with extra steps, which the Songs table already is.
     */
    public const MAX_SIZE = 500;

    /** What the form offers a new mix: about three hours of music. */
    public const DEFAULT_SIZE = 50;

    /**
     * The rules as an array, the order as its enum, and the two numbers as integers — so the
     * resolver reads `$mix->rules['genres']` and `$mix->sort->order()` without parsing anything,
     * and a JSON column that came back as a string can never reach MixRule::apply().
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'rules' => 'array',
            'sort' => MixSort::class,
            'size' => 'integer',
            'seed' => 'integer',
        ];
    }

    /**
     * A new mix draws a seed of its own, so two random mixes over the same rules do not come
     * out in the same order. Only when none was given — a test or a factory may want a fixed
     * one, and the reshuffle writes its own.
     */
    protected static function booted(): void
    {
        static::creating(function (Mix $mix): void {
            $mix->seed ??= self::freshSeed();
        });
    }

    /**
     * A seed for a random draw. Positive and inside a signed 32-bit integer, so it fits the
     * unsigned column on every engine and survives the trip through JSON untouched.
     */
    public static function freshSeed(): int
    {
        return random_int(1, 2_147_483_647);
    }

    /** Its owner — whose stars and listening its rules read. @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
