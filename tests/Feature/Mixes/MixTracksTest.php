<?php

namespace Tests\Feature\Mixes;

use App\Enums\MixSort;
use App\Models\Artist;
use App\Models\Collection;
use App\Models\Genre;
use App\Models\Mix;
use App\Models\Play;
use App\Models\Rating;
use App\Models\Track;
use App\Models\User;
use App\Services\Mixes\MixTracks;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * What a mix's rules, order and size come to (docs/mixes.md → "The rules", "Order and size").
 *
 * ONE TEST PER RULE, each with a song that passes and a song that does not, so a rule that
 * stopped narrowing — or narrowed everything away — fails on its own name. Then the orders, the
 * size's cut, and the two properties of a random draw a listener actually notices: it holds
 * still between visits, and a new song does not turn the whole mix over.
 *
 * THE OWNER'S, ALWAYS: the stars and plays rules are asked with a second account's ratings and
 * listening in the library too, so a resolver that read "anybody's" would let their songs in.
 *
 * AND THE MINUTE'S CACHE behind a share link (`cachedFor`): a resolved list is reused across
 * instances, so the last tests pin what may and may not reach through it — an edit and a redraw
 * at once, a change outside the mix once the minute is up — and that the owner's own resolve
 * (`for`) never reads it.
 */
class MixTracksTest extends TestCase
{
    use RefreshDatabase;

    /** The owner every mix here belongs to. */
    private User $owner;

    /** Create the owner. */
    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
    }

    /**
     * A mix of the owner's with these rules, the given order, and room for everything.
     *
     * @param  array<string, mixed>  $rules
     */
    private function mix(array $rules = [], MixSort $sort = MixSort::Newest, int $size = 500): Mix
    {
        return Mix::factory()->for($this->owner)->create(['rules' => $rules, 'sort' => $sort, 'size' => $size]);
    }

    /**
     * Many songs at once, all on one record by one artist in one genre: the genre factory draws
     * unique names from a small pool, and a draw over dozens of songs would exhaust it.
     */
    private function manySongs(int $count): void
    {
        $genre = Genre::factory()->create();
        $artist = Artist::factory()->create();
        $record = Collection::factory()->create(['album_artist_id' => $artist->id]);

        Track::factory()->count($count)->create([
            'genre_id' => $genre->id,
            'artist_id' => $artist->id,
            'collection_id' => $record->id,
        ]);
    }

    /**
     * The ids the mix holds, sorted, for set comparisons.
     *
     * @return list<string>
     */
    private function heldIds(Mix $mix): array
    {
        $ids = MixTracks::for($mix->fresh())->ids();
        sort($ids);

        return $ids;
    }

    /**
     * The given tracks' ids, sorted the same way.
     *
     * @return list<string>
     */
    private function idsOf(Track ...$tracks): array
    {
        $ids = array_map(fn (Track $track): string => $track->id, $tracks);
        sort($ids);

        return $ids;
    }

    public function test_a_mix_with_no_rules_is_every_song_and_never_a_chapter(): void
    {
        $songs = Track::factory()->count(3)->create();
        Track::factory()->audiobook()->create();

        $this->assertSame($this->idsOf(...$songs), $this->heldIds($this->mix()));
    }

    public function test_genres_keep_songs_in_any_of_them(): void
    {
        [$metal, $doom, $pop] = Genre::factory()->count(3)->create();
        $a = Track::factory()->create(['genre_id' => $metal->id]);
        $b = Track::factory()->create(['genre_id' => $doom->id]);
        Track::factory()->create(['genre_id' => $pop->id]);

        $this->assertSame($this->idsOf($a, $b), $this->heldIds($this->mix(['genres' => [$metal->id, $doom->id]])));
    }

    public function test_artists_keep_what_they_perform_and_what_sits_on_their_records(): void
    {
        // The artist trap (CLAUDE.md): their own record holds a song tagged to a guest, and a
        // compilation holds a song of theirs. Both are theirs; the stranger's is not.
        $artist = Artist::factory()->create();
        $guest = Artist::factory()->create();
        $ownRecord = Collection::factory()->create(['album_artist_id' => $artist->id]);
        $performed = Track::factory()->create(['artist_id' => $artist->id, 'collection_id' => $ownRecord->id]);
        $feature = Track::factory()->create(['artist_id' => $guest->id, 'collection_id' => $ownRecord->id]);
        $onCompilation = Track::factory()->create([
            'artist_id' => $artist->id,
            'collection_id' => Collection::factory()->create(['album_artist_id' => null])->id,
        ]);
        Track::factory()->create(['artist_id' => $guest->id]);

        $this->assertSame(
            $this->idsOf($performed, $feature, $onCompilation),
            $this->heldIds($this->mix(['artists' => [$artist->id]])),
        );
    }

    public function test_years_read_the_records_year_from_and_to_inclusive(): void
    {
        $at = fn (int $year): Track => Track::factory()->create([
            'collection_id' => Collection::factory()->create(['year' => $year])->id,
            // The file's own tag disagrees on purpose: the record's year is the one shown,
            // so it is the one a rule reads.
            'year' => 1900,
        ]);
        $early = $at(1989);
        $first = $at(1990);
        $last = $at(1999);
        $late = $at(2000);

        $this->assertSame($this->idsOf($first, $last), $this->heldIds($this->mix(['yearFrom' => 1990, 'yearTo' => 1999])));
        $this->assertSame($this->idsOf($last, $late), $this->heldIds($this->mix(['yearFrom' => 1999])));
        $this->assertSame($this->idsOf($early, $first), $this->heldIds($this->mix(['yearTo' => 1990])));
    }

    public function test_min_stars_reads_the_owners_own_stars_for_the_song(): void
    {
        $loved = Track::factory()->create();
        $liked = Track::factory()->create();
        $othersFavourite = Track::factory()->create();
        $unrated = Track::factory()->create();

        Rating::query()->create(['user_id' => $this->owner->id, 'track_id' => $loved->id, 'stars' => 5]);
        Rating::query()->create(['user_id' => $this->owner->id, 'track_id' => $liked->id, 'stars' => 3]);
        Rating::query()->create(['user_id' => User::factory()->create()->id, 'track_id' => $othersFavourite->id, 'stars' => 5]);

        // The record's stars are a different opinion and do not count for its songs.
        Rating::query()->create(['user_id' => $this->owner->id, 'collection_id' => $unrated->collection_id, 'stars' => 5]);

        $this->assertSame($this->idsOf($loved), $this->heldIds($this->mix(['minStars' => 4])));
        $this->assertSame($this->idsOf($loved, $liked), $this->heldIds($this->mix(['minStars' => 3])));
    }

    public function test_min_plays_counts_the_owners_listens_only(): void
    {
        $favourite = Track::factory()->create();
        $once = Track::factory()->create();
        $othersFavourite = Track::factory()->create();

        Play::factory()->count(3)->create(['user_id' => $this->owner->id, 'track_id' => $favourite->id]);
        Play::factory()->create(['user_id' => $this->owner->id, 'track_id' => $once->id]);
        Play::factory()->count(5)->create(['track_id' => $othersFavourite->id]);

        $this->assertSame($this->idsOf($favourite), $this->heldIds($this->mix(['minPlays' => 3])));
    }

    public function test_not_played_in_keeps_songs_left_alone_and_songs_never_played(): void
    {
        $recent = Track::factory()->create();
        $forgotten = Track::factory()->create();
        $never = Track::factory()->create();
        $othersRecent = Track::factory()->create();

        Play::factory()->create(['user_id' => $this->owner->id, 'track_id' => $recent->id, 'played_at' => now()->subDays(10)]);
        Play::factory()->create(['user_id' => $this->owner->id, 'track_id' => $forgotten->id, 'played_at' => now()->subDays(200)]);
        // Somebody else's listening does not make a song "recently played" for the owner.
        Play::factory()->create(['track_id' => $othersRecent->id, 'played_at' => now()->subDay()]);

        $this->assertSame(
            $this->idsOf($forgotten, $never, $othersRecent),
            $this->heldIds($this->mix(['notPlayedDays' => 90])),
        );
    }

    public function test_added_reads_the_files_mtime(): void
    {
        $fresh = Track::factory()->create(['modified_at' => now()->subDays(3)]);
        Track::factory()->create(['modified_at' => now()->subDays(40)]);

        $this->assertSame($this->idsOf($fresh), $this->heldIds($this->mix(['addedDays' => 30])));
    }

    public function test_every_rule_must_hold_at_once(): void
    {
        $genre = Genre::factory()->create();
        $both = Track::factory()->create(['genre_id' => $genre->id, 'modified_at' => now()->subDay()]);
        Track::factory()->create(['genre_id' => $genre->id, 'modified_at' => now()->subYear()]);
        Track::factory()->create(['modified_at' => now()->subDay()]);

        $this->assertSame($this->idsOf($both), $this->heldIds($this->mix(['genres' => [$genre->id], 'addedDays' => 7])));
    }

    public function test_newest_orders_by_the_files_mtime_and_the_size_cuts_the_rest(): void
    {
        $oldest = Track::factory()->create(['modified_at' => now()->subDays(30)]);
        $middle = Track::factory()->create(['modified_at' => now()->subDays(20)]);
        $newest = Track::factory()->create(['modified_at' => now()->subDays(10)]);

        $this->assertSame([$newest->id, $middle->id], MixTracks::for($this->mix(size: 2))->ids());
        $this->assertNotContains($oldest->id, MixTracks::for($this->mix(size: 2))->ids());
    }

    public function test_most_played_orders_by_the_owners_listens(): void
    {
        $twice = Track::factory()->create(['name' => 'B']);
        $thrice = Track::factory()->create(['name' => 'C']);
        $never = Track::factory()->create(['name' => 'A']);

        Play::factory()->count(2)->create(['user_id' => $this->owner->id, 'track_id' => $twice->id]);
        Play::factory()->count(3)->create(['user_id' => $this->owner->id, 'track_id' => $thrice->id]);
        // Another listener's ten plays must not lift a song the owner never played.
        Play::factory()->count(10)->create(['track_id' => $never->id]);

        $this->assertSame(
            [$thrice->id, $twice->id, $never->id],
            MixTracks::for($this->mix(sort: MixSort::MostPlayed))->ids(),
        );
    }

    public function test_album_order_plays_record_by_record(): void
    {
        $newer = Collection::factory()->create(['year' => 2010, 'name' => 'Later']);
        $older = Collection::factory()->create(['year' => 1990, 'name' => 'Earlier']);
        $secondOfNewer = Track::factory()->create(['collection_id' => $newer->id, 'disc' => 1, 'track' => 2]);
        $firstOfNewer = Track::factory()->create(['collection_id' => $newer->id, 'disc' => 1, 'track' => 1]);
        $firstOfOlder = Track::factory()->create(['collection_id' => $older->id, 'disc' => 1, 'track' => 1]);

        $this->assertSame(
            [$firstOfNewer->id, $secondOfNewer->id, $firstOfOlder->id],
            MixTracks::for($this->mix(sort: MixSort::Album))->ids(),
        );
    }

    public function test_album_order_keeps_two_records_sharing_a_name_and_a_year_apart(): void
    {
        // Same name, same year: without the record itself in the order, disc and track would
        // decide alone and the two would take turns, track one of each, then track two of each.
        $first = Collection::factory()->create(['year' => 2001, 'name' => 'Greatest Hits']);
        $second = Collection::factory()->create(['year' => 2001, 'name' => 'Greatest Hits']);
        $tracks = [];
        foreach ([$first, $second] as $record) {
            foreach ([1, 2] as $number) {
                $tracks[$record->id][] = Track::factory()->create(['collection_id' => $record->id, 'disc' => 1, 'track' => $number])->id;
            }
        }

        $held = MixTracks::for($this->mix(sort: MixSort::Album))->ids();

        $this->assertContains($held, [
            [...$tracks[$first->id], ...$tracks[$second->id]],
            [...$tracks[$second->id], ...$tracks[$first->id]],
        ]);
    }

    public function test_a_random_draw_holds_still_between_visits(): void
    {
        $this->manySongs(30);
        $mix = $this->mix(sort: MixSort::Random, size: 10);

        $first = MixTracks::for($mix->fresh())->ids();

        $this->assertCount(10, $first);
        $this->assertSame($first, MixTracks::for($mix->fresh())->ids());
    }

    public function test_a_new_song_takes_its_place_without_turning_the_draw_over(): void
    {
        $this->manySongs(30);
        $mix = $this->mix(sort: MixSort::Random, size: 10);
        $before = MixTracks::for($mix->fresh())->ids();

        $newcomer = Track::factory()->create(['genre_id' => Track::query()->value('genre_id')]);
        $after = MixTracks::for($mix->fresh())->ids();

        // Either the newcomer ranked outside the ten and nothing moved, or it pushed exactly the
        // last one out — never a reshuffle of the songs that were already there.
        $expected = array_values(array_filter($after, fn (string $id): bool => $id !== $newcomer->id));
        $this->assertSame($expected, array_slice($before, 0, count($expected)));
    }

    public function test_a_new_seed_draws_again(): void
    {
        $this->manySongs(40);
        $mix = $this->mix(sort: MixSort::Random, size: 10);
        $before = MixTracks::for($mix->fresh())->ids();

        $mix->update(['seed' => $mix->seed + 1]);

        $this->assertNotSame($before, MixTracks::for($mix->fresh())->ids());
    }

    public function test_the_count_matches_what_the_mix_holds(): void
    {
        Track::factory()->count(7)->create();

        $this->assertSame(5, MixTracks::for($this->mix(size: 5))->count());
        $this->assertSame(7, MixTracks::for($this->mix(size: 50))->count());
    }

    public function test_a_rule_naming_a_genre_that_is_gone_matches_nothing(): void
    {
        Track::factory()->count(2)->create();

        $this->assertSame([], $this->heldIds($this->mix(['genres' => ['9f1d6b0e-0000-4000-8000-000000000000']])));
    }

    public function test_a_second_request_reuses_the_resolved_list(): void
    {
        // The reason for the cache: every cover and stream behind a mix's share link asks again,
        // and a random mix's resolve reads every candidate in the library.
        $this->manySongs(20);
        $mix = $this->mix(sort: MixSort::Random, size: 5);

        $first = $this->trackReads(fn (): array => MixTracks::cachedFor($mix->fresh())->ids());
        $second = $this->trackReads(fn (): array => MixTracks::cachedFor($mix->fresh())->ids());

        $this->assertGreaterThan(0, $first, 'the first ask resolves');
        $this->assertSame(0, $second, 'the second reads the list it left behind');
    }

    public function test_the_owners_own_resolve_never_reads_the_cache(): void
    {
        // A star just given has to land in "my five-star songs" the moment the owner looks, so
        // only the share space trades freshness for the minute.
        Track::factory()->create(['modified_at' => now()->subDays(2)]);
        $mix = $this->mix(size: 1);
        MixTracks::cachedFor($mix->fresh())->ids();

        $newest = Track::factory()->create(['modified_at' => now()]);

        $this->assertSame([$newest->id], MixTracks::for($mix->fresh())->ids());
    }

    public function test_a_redraw_is_a_new_draw_at_once(): void
    {
        // As MixShuffleController does it: a new seed WITHOUT touching `updated_at`, so a key
        // built on the timestamp alone would serve the old draw for a minute.
        $this->manySongs(40);
        $mix = $this->mix(sort: MixSort::Random, size: 10);
        $before = MixTracks::cachedFor($mix->fresh())->ids();

        Mix::withoutTimestamps(fn () => $mix->update(['seed' => $mix->seed + 1]));
        $after = MixTracks::cachedFor($mix->fresh())->ids();

        $this->assertNotSame($before, $after);
        Cache::flush();
        $this->assertSame(MixTracks::cachedFor($mix->fresh())->ids(), $after, 'and it is the new seed\'s draw');
    }

    public function test_an_edit_shows_at_once_even_inside_the_same_second(): void
    {
        // Timestamps store whole seconds, so two saves in one second share an `updated_at`; the
        // rules themselves are in the key.
        $rock = Genre::factory()->create();
        $jazz = Genre::factory()->create();
        $guitar = Track::factory()->create(['genre_id' => $rock->id]);
        $sax = Track::factory()->create(['genre_id' => $jazz->id]);
        $mix = $this->mix(['genres' => [$rock->id]]);

        $this->assertSame([$guitar->id], MixTracks::cachedFor($mix->fresh())->ids());

        Mix::withoutTimestamps(fn () => $mix->update(['rules' => ['genres' => [$jazz->id]]]));

        $this->assertSame([$sax->id], MixTracks::cachedFor($mix->fresh())->ids());
    }

    public function test_a_change_outside_the_mix_arrives_when_the_minute_is_up(): void
    {
        // The trade the cache makes, pinned so it stays a minute: a new file is not in the key,
        // so it waits out the cached list — and is there the moment that list expires.
        Track::factory()->create(['modified_at' => now()->subDays(2)]);
        $mix = $this->mix(size: 1);
        $before = MixTracks::cachedFor($mix->fresh())->ids();

        $newest = Track::factory()->create(['modified_at' => now()]);

        $this->assertSame($before, MixTracks::cachedFor($mix->fresh())->ids());

        $this->travel(MixTracks::CACHE_SECONDS + 1)->seconds();

        $this->assertSame([$newest->id], MixTracks::cachedFor($mix->fresh())->ids());
    }

    /** How many queries naming `tracks` running `$ask` costs. */
    private function trackReads(callable $ask): int
    {
        $reads = 0;
        DB::listen(function (QueryExecuted $query) use (&$reads): void {
            if (str_contains($query->sql, '"tracks"')) {
                $reads++;
            }
        });

        $ask();

        return $reads;
    }
}
