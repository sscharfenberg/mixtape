<?php

declare(strict_types=1);

namespace App\Services\Mixes;

use App\Enums\MixRule;
use App\Enums\MixSort;
use App\Enums\TrackType;
use App\Models\Mix;
use App\Services\Music\FannedCovers;
use App\Services\Music\QueuePayload;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * The songs a mix holds right now — the ONE place a mix's rules, order and size become tracks
 * (docs/mixes.md → "Resolved on every request").
 *
 * EVERYTHING THAT SHOWS A MIX ASKS THIS: its own page, the playlists listing's count, the
 * export, and — through ShareGrant — the guest page and both media routes behind a link. Written
 * twice, "the mix" would drift between the page and the stream, and the drift would read as a
 * guest's player stopping silently on one song.
 *
 * THE ANSWER IS AN ORDERED LIST OF IDS ({@see ids}), resolved once per instance and then reused
 * for every question asked of it: the page's rows, the facts above them, whether a track is in
 * the mix. A random mix's order is decided in PHP (MixSort::rank says why), so the ids are the
 * one representation both kinds of order share.
 *
 * BEHIND A SHARE LINK, HELD IN THE CACHE FOR A MINUTE ({@see cachedFor}, {@see CACHE_SECONDS}).
 * A shared mix is asked again by every cover and every stream a guest's page requests — hundreds
 * for a long mix scrolled once — and a random mix's resolve plucks and hashes every candidate in
 * the library each time. The key is everything about the MIX that decides its songs (its rules,
 * sort, size, seed, and `updated_at` for good measure), so an edit or a "draw again" is a new key
 * and shows at once. What the key cannot see is a change OUTSIDE the mix — a new file, a star, a
 * play its rules read — and that reaches a guest when the minute runs out. The owner's own page,
 * the listing's count and the export resolve afresh ({@see for}): they are asked once per visit,
 * and a star just given has to land in "my five-star songs" the moment the owner looks.
 */
final class MixTracks
{
    /**
     * How long a resolved list is reused, in seconds.
     *
     * Long enough to cover a guest's page and the burst of media requests it sets off; short
     * enough that a new star or a rescan is visible by the time anybody looks again.
     */
    public const CACHE_SECONDS = 60;

    /** The resolved ids, in the mix's order, once {@see ids} has run. @var list<string>|null */
    private ?array $ids = null;

    /** The payload rows for those ids, once {@see rows} has fetched them. @var list<object>|null */
    private ?array $rows = null;

    /** The mix every question is about, and whether its resolved list may come from the cache. */
    public function __construct(private readonly Mix $mix, private readonly bool $cached = false) {}

    /** The mix's songs as they are this instant — the owner's page, count and export. */
    public static function for(Mix $mix): self
    {
        return new self($mix);
    }

    /**
     * The mix's songs through the minute's cache — for the share space alone, whose media routes
     * ask once per cover and per stream (see the class note for what the minute can delay).
     */
    public static function cachedFor(Mix $mix): self
    {
        return new self($mix, cached: true);
    }

    /**
     * Every song the mix's rules let through, before its order and size pick from them.
     *
     * Music only (MixRule's class note says why), then each rule the mix sets, in the registry's
     * order. A mix with no rules at all is the whole music library, which is a legitimate mix:
     * "fifty songs at random".
     */
    public function candidates(): Builder
    {
        $query = QueuePayload::query()->where('tracks.type', TrackType::Music->value);
        $rules = $this->mix->rules ?? [];

        foreach (MixRule::cases() as $rule) {
            $value = $rule->normalise($rules[$rule->value] ?? null);

            if ($value !== null) {
                $rule->apply($query, $value, $this->mix->user);
            }
        }

        return $query;
    }

    /**
     * The ids of the songs the mix holds, in its order — at most `size` of them.
     *
     * A random mix ranks every candidate by its per-song hash and keeps the lowest; every other
     * sort is an `ORDER BY … LIMIT` in SQL. Ties on the hash (two different songs with one
     * 64-bit value) fall back to the id, so even that cannot make the draw unstable.
     *
     * Held on the instance, so one request asking several questions resolves once — and, for an
     * instance from {@see cachedFor}, read through the cache first (see the class note).
     *
     * @return list<string>
     */
    public function ids(): array
    {
        return $this->ids ??= $this->cached
            ? Cache::remember($this->cacheKey(), self::CACHE_SECONDS, fn (): array => $this->resolve())
            : $this->resolve();
    }

    /**
     * The cache key for this mix's songs: its id plus a hash of everything on the row that
     * decides them.
     *
     * The rules, sort, size and seed are hashed THEMSELVES rather than trusted to `updated_at`,
     * for two reasons: "draw again" changes the seed and deliberately leaves `updated_at` alone
     * (MixShuffleController), and timestamps store whole seconds, so two edits inside one second
     * would share a stamp. `updated_at` rides along so an edit to any column is a fresh resolve.
     */
    private function cacheKey(): string
    {
        return 'mix-tracks:'.$this->mix->id.':'.hash('xxh128', (string) json_encode([
            $this->mix->rules ?? [],
            $this->mix->sort->value,
            $this->mix->size,
            $this->mix->seed,
            $this->mix->updated_at?->getTimestamp(),
        ]));
    }

    /**
     * How many songs the mix holds — the number the playlists listing shows.
     *
     * Counted rather than resolved: the listing shows one number per mix and no songs, so
     * ranking a whole random draw to count it would be work thrown away. The size caps it,
     * which is the same number {@see ids} would come to.
     */
    public function count(): int
    {
        if ($this->ids !== null) {
            return count($this->ids);
        }

        return min($this->candidates()->count(), $this->mix->size);
    }

    /**
     * A query over exactly the songs the mix holds, unordered, for a caller that adds its own
     * select — ShareGrant's grant, a total, an existence check.
     *
     * A `whereIn` over the resolved ids rather than the rules again, so the set it describes
     * includes the order's cut: without it, a track ranked fifty-first would pass the rules and
     * still stream through a link to a mix of fifty.
     */
    public function query(): Builder
    {
        return QueuePayload::query()->whereIn('tracks.id', $this->ids());
    }

    /**
     * The songs as queue entries, in the mix's order — what the player is handed.
     *
     * @return list<array<string, mixed>>
     */
    public function entries(): array
    {
        return array_map(fn (object $row): array => QueuePayload::entry($row), $this->rows());
    }

    /**
     * The songs as the mix page's rows: a queue entry plus what PlaylistTracks shows on top of
     * one, in the same shape a playlist's rows have so the same list can draw them.
     *
     * `entryId` is the track's own id — a mix cannot hold a song twice, so it is unique down the
     * list, which is all a row's key needs. `year` is the record's, as on a playlist's rows.
     *
     * @return list<array<string, mixed>>
     */
    public function pageRows(): array
    {
        return array_map(fn (object $row): array => QueuePayload::entry($row) + [
            'entryId' => $row->id,
            'year' => $row->album_year === null ? null : (int) $row->album_year,
            'path' => $row->path,
        ], $this->rows());
    }

    /**
     * Up to three of the mix's covers for the hero's fanned sleeves, keyed by RECORD so ten songs
     * off one album are one sleeve — the reason PlaylistController gives for its own fan.
     *
     * @return array<int, string>
     */
    public function covers(): array
    {
        return FannedCovers::pick(array_map(
            fn (object $row): array => [$row->collection_id ?? $row->id, QueuePayload::entry($row)['coverUrl']],
            $this->rows(),
        ));
    }

    /**
     * The total playing time in raw seconds, or null when not one song carries a duration — the
     * same null-over-nothing reading the playlist hero hangs its tile on.
     */
    public function duration(): ?float
    {
        $durations = array_filter(
            array_map(fn (object $row): ?float => $row->duration === null ? null : (float) $row->duration, $this->rows()),
            fn (?float $seconds): bool => $seconds !== null,
        );

        return $durations === [] ? null : (float) array_sum($durations);
    }

    /**
     * The songs as the export writes them, in the mix's order — the five values one line of an
     * .m3u needs (PlaylistExport::renderEntries). `type` is always music here, and travels all
     * the same because it is what the renderer picks each entry's prefix by.
     *
     * @return list<object{path: string, name: string, duration: float|null, artist: string|null, type: string}>
     */
    public function exportRows(): array
    {
        return array_map(fn (object $row): object => (object) [
            'path' => $row->path,
            'name' => $row->name,
            'duration' => $row->duration,
            'artist' => $row->artist_name,
            'type' => $row->type,
        ], $this->rows());
    }

    /**
     * The payload rows for the resolved ids, put back into the mix's order.
     *
     * Fetched by id and re-ordered here, because the order is the id list's and SQL has no way to
     * be told it without restating the sort — which for a random mix it could not do at all.
     *
     * @return list<object>
     */
    private function rows(): array
    {
        return $this->rows ??= $this->fetchRows();
    }

    /**
     * Fetch {@see rows} — once per instance, since the page asks for its rows, its covers and its
     * facts from the same songs.
     *
     * @return list<object>
     */
    private function fetchRows(): array
    {
        $ids = $this->ids();

        if ($ids === []) {
            return [];
        }

        $byId = QueuePayload::selectFrom(QueuePayload::query()->whereIn('tracks.id', $ids))
            ->addSelect(['collections.year as album_year', 'tracks.path'])
            ->get()
            ->keyBy('id');

        $rows = [];

        foreach ($ids as $id) {
            if ($byId->has($id)) {
                $rows[] = $byId->get($id);
            }
        }

        return $rows;
    }

    /**
     * Rank the candidates and keep the first `size` — see {@see ids}.
     *
     * @return list<string>
     */
    private function resolve(): array
    {
        $size = $this->mix->size;

        if ($this->mix->sort === MixSort::Random) {
            $seed = $this->mix->seed;
            $ranked = $this->candidates()
                ->pluck('tracks.id')
                ->map(fn (string $id): array => [MixSort::rank($seed, $id), $id])
                ->all();

            usort($ranked, fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

            return array_column(array_slice($ranked, 0, $size), 1);
        }

        return $this->mix->sort
            ->order($this->candidates(), $this->mix->user)
            ->limit($size)
            ->pluck('tracks.id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all();
    }
}
