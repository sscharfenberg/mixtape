<?php

declare(strict_types=1);

namespace App\Enums;

use App\Models\User;
use App\Services\Music\ArtistCredits;
use Illuminate\Database\Query\Builder;
use Illuminate\Validation\Rule;

/**
 * Every condition a mix can set (docs/mixes.md → "The rules"), and what each one means.
 *
 * A REGISTRY, the way SearchKind and SongFilter are: a case is a rule, its value is the key it
 * is stored under in `mixes.rules`, and {@see apply} is the only place that rule is defined. The
 * form, the validation and the resolver all walk `cases()`, so a new rule is a case, a
 * translation and a field — never a branch in the resolver.
 *
 * ALL OF THEM AT ONCE. A mix keeps the songs that pass every rule it sets; a rule it does not set
 * is no rule at all. The two list rules are each an "any of" — songs in ANY of the chosen genres,
 * by ANY of the chosen artists — because "Metal and Doom" means both shelves, and a song has only
 * one genre to match.
 *
 * MUSIC ONLY: the resolver narrows to `tracks.type = music` before any rule runs. A chapter of an
 * audiobook is a slice of one work, not a song to mix.
 *
 * THE OWNER'S, ALWAYS. The stars and listening rules read the mix owner's ratings and plays, not
 * the reader's — the only other reader a mix has is a guest with a link, and what that link
 * shares is the owner's mix.
 */
enum MixRule: string
{
    /** Songs in any of these genres. */
    case Genres = 'genres';

    /** Songs by any of these artists, credited either way — see {@see apply}. */
    case Artists = 'artists';

    /** Songs from records of this year or later — the album's year, the one every page shows. */
    case YearFrom = 'yearFrom';

    /** Songs from records of this year or earlier. */
    case YearTo = 'yearTo';

    /** Songs the owner gave at least this many stars. */
    case MinStars = 'minStars';

    /** Songs the owner has played at least this many times. */
    case MinPlays = 'minPlays';

    /** Songs the owner has not played in this many days — including songs never played at all. */
    case NotPlayedDays = 'notPlayedDays';

    /** Songs whose file arrived in the last this-many days. */
    case AddedDays = 'addedDays';

    /** How many genres or artists one list rule may name — a mix is a choice, not a catalogue. */
    public const MAX_LIST = 50;

    /**
     * Whether the rule's value is a list of ids rather than one number.
     *
     * The two shapes are validated and normalised differently, and the form draws a picker for
     * one and a number field for the other.
     */
    public function isList(): bool
    {
        return $this === self::Genres || $this === self::Artists;
    }

    /**
     * The validation rules for this rule's value, keyed by the request field each one checks.
     *
     * Every rule is OPTIONAL — a blank field is no condition, which ConvertEmptyStringsToNull
     * delivers as a null. The bounds are the widest a person could mean, so the only values
     * refused are ones that cannot be meant: a year of 20000, a negative number of days, stars
     * outside one to five. That a year range runs the right way round is checked after these,
     * across two fields (ValidatesMix).
     *
     * A list names ids that must exist — a genre or artist removed by a rescan is refused on the
     * next save rather than stored to match nothing. One the rescan RENAMED is not removed: the scan
     * rewrites the stored id to the new row (LibraryScanService::relinkMixRule).
     *
     * @return array<string, list<mixed>>
     */
    public function validation(): array
    {
        $field = 'rules.'.$this->value;

        return match ($this) {
            self::Genres => [
                $field => ['nullable', 'array', 'max:'.self::MAX_LIST],
                $field.'.*' => ['uuid', 'distinct', Rule::exists('genres', 'id')],
            ],
            self::Artists => [
                $field => ['nullable', 'array', 'max:'.self::MAX_LIST],
                $field.'.*' => ['uuid', 'distinct', Rule::exists('artists', 'id')],
            ],
            self::YearFrom, self::YearTo => [$field => ['nullable', 'integer', 'between:1000,2999']],
            self::MinStars => [$field => ['nullable', 'integer', 'between:1,5']],
            self::MinPlays => [$field => ['nullable', 'integer', 'between:1,100000']],
            self::NotPlayedDays, self::AddedDays => [$field => ['nullable', 'integer', 'between:1,36500']],
        };
    }

    /**
     * The validated value as it is stored, or null when the rule is not set.
     *
     * An empty list and a null are both "no rule", and dropping them here is what lets
     * {@see apply} assume a value is always a real condition. Numbers arrive as strings from a
     * form and are stored as integers, so the stored JSON compares the same way it reads.
     *
     * @return list<string>|int|null
     */
    public function normalise(mixed $value): array|int|null
    {
        if ($this->isList()) {
            $ids = array_values(array_unique(array_map('strval', (array) $value)));

            return $ids === [] ? null : $ids;
        }

        return $value === null ? null : (int) $value;
    }

    /**
     * Narrow a query over `tracks` to the songs this rule lets through.
     *
     * Every subquery is CORRELATED OR SEMI-JOINED ON AN INDEX, never a join that could repeat a
     * row: a song played twelve times is still one song in the mix.
     *
     *   - Artists go through ArtistCredits, because "their songs" is the union of what they
     *     perform and what sits on their records (CLAUDE.md → "An ARTIST is credited two ways").
     *     A mix of one artist plays the same songs their own page plays.
     *   - Years are the RECORD'S (`collections.year`), the year every page shows. A file's own
     *     year tag is evidence the album's year is reconciled from and is not read on every row
     *     yet (the `add_year_to_tracks` migration says why), so a rule on it would silently miss
     *     songs. A loose file filed under no record has no year to match.
     *   - Stars are the owner's own for that SONG. An album's stars are a different opinion
     *     (docs/ratings.md), and a song from a five-star album is not thereby a five-star song.
     *   - Played-at-least groups the owner's plays once and keeps the tracks whose count clears
     *     the bar, on the `(user_id, track_id)` index.
     *   - Not-played-in reads as a NOT EXISTS over the window, so a song never played at all
     *     passes — "not played in ninety days" is true of it, and that is the song a reader
     *     setting this rule is usually looking for.
     *   - Added reads the FILE'S mtime, the same column SongFilter's "added this week" reads and
     *     for the reason it gives there.
     *
     * @param  list<string>|int  $value  as {@see normalise} stored it
     */
    public function apply(Builder $tracks, array|int $value, User $owner): Builder
    {
        return match ($this) {
            self::Genres => $tracks->whereIn('tracks.genre_id', (array) $value),
            self::Artists => ArtistCredits::of($tracks, (array) $value),
            self::YearFrom => $tracks->whereIn('tracks.collection_id', fn (Builder $records) => $records
                ->select('collections.id')
                ->from('collections')
                ->where('collections.year', '>=', $value)),
            self::YearTo => $tracks->whereIn('tracks.collection_id', fn (Builder $records) => $records
                ->select('collections.id')
                ->from('collections')
                ->where('collections.year', '<=', $value)),
            self::MinStars => $tracks->whereExists(fn (Builder $ratings) => $ratings
                ->selectRaw('1')
                ->from('ratings')
                ->whereColumn('ratings.track_id', 'tracks.id')
                ->where('ratings.user_id', $owner->id)
                ->where('ratings.stars', '>=', $value)),
            self::MinPlays => $tracks->whereIn('tracks.id', fn (Builder $plays) => $plays
                ->select('plays.track_id')
                ->from('plays')
                ->where('plays.user_id', $owner->id)
                ->groupBy('plays.track_id')
                ->havingRaw('count(*) >= ?', [$value])),
            self::NotPlayedDays => $tracks->whereNotExists(fn (Builder $plays) => $plays
                ->selectRaw('1')
                ->from('plays')
                ->whereColumn('plays.track_id', 'tracks.id')
                ->where('plays.user_id', $owner->id)
                ->where('plays.played_at', '>=', now()->subDays((int) $value))),
            self::AddedDays => $tracks->where('tracks.modified_at', '>=', now()->subDays((int) $value)),
        };
    }
}
