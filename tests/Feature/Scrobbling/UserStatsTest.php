<?php

namespace Tests\Feature\Scrobbling;

use App\Enums\CollectionType;
use App\Enums\TrackType;
use App\Models\Artist;
use App\Models\Collection;
use App\Models\Play;
use App\Models\ScrobbleToken;
use App\Models\Track;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * A scrobbler's charts — `GET /api/listenbrainz/1/stats/user/{name}/{artists|releases|recordings|
 * listening-activity}` (docs/scrobbling.md → Charts).
 *
 * Pinned:
 *
 *   - THE SHAPE PANO SCROBBLER PARSES, every key present, and a page with the total it is a page of.
 *   - THE APP'S DEFINITIONS: an artist is credited as performer and album artist both, a chapter
 *     is never a song (but is listening), and only the owner's own listens count.
 *   - EACH RANGE IS ITS OWN DAYS ON THE INSTANCE'S CALENDAR — last week is last Monday to this
 *     Monday in Berlin, not in UTC.
 *   - THE ACTIVITY IS THE PICKED PERIOD ALONE, one bar per day, month or year.
 *   - A TOKEN READS ITS OWN ACCOUNT, and another name answers as a name nobody holds.
 *
 * "Today" is Wednesday 16 December 2026, noon UTC, for every test.
 */
class UserStatsTest extends TestCase
{
    use RefreshDatabase;

    private User $reader;

    private string $plaintext;

    /** A reader with one connected device, on a fixed Wednesday. */
    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-16 12:00:00');
        $this->reader = User::factory()->create(['name' => 'Ash']);
        $this->plaintext = ScrobbleToken::mint($this->reader, 'Pixel')['plaintext'];
    }

    /** A GET as the app sends it. */
    private function read(string $path): TestResponse
    {
        return $this->getJson('/api/listenbrainz/1/'.$path, ['Authorization' => 'token '.$this->plaintext]);
    }

    /** A chart's payload for the owner. */
    private function chart(string $chart, string $query = ''): array
    {
        return $this->read("stats/user/Ash/{$chart}?{$query}")->assertOk()->json('payload');
    }

    /** A song by `$artist` on `$album`, each made if not given. */
    private function song(string $name, ?Artist $artist = null, ?Collection $album = null): Track
    {
        return Track::factory()->create([
            'name' => $name,
            'artist_id' => ($artist ?? Artist::factory()->create())->id,
            'collection_id' => ($album ?? Collection::factory()->create())->id,
        ]);
    }

    /** One listen of `$track` at `$at`, a stored instant (UTC), by the reader unless said otherwise. */
    private function listen(Track $track, string $at = '2026-12-15 10:00:00', ?User $user = null, int $times = 1): void
    {
        Play::factory()->count($times)->create(['user_id' => ($user ?? $this->reader)->id, 'track_id' => $track->id, 'played_at' => $at]);
    }

    /** How many listens the activity chart counts across `$range`. */
    private function listensIn(string $range): int
    {
        return array_sum(array_column($this->chart('listening-activity', "range={$range}")['listening_activity'], 'listen_count'));
    }

    public function test_the_charts_rank_the_owners_listens_in_the_shape_the_app_parses(): void
    {
        $radiohead = Artist::factory()->create(['name' => 'Radiohead']);
        $ok = Collection::factory()->create(['name' => 'OK Computer', 'album_artist_id' => $radiohead->id]);
        $airbag = $this->song('Airbag', $radiohead, $ok);
        $other = $this->song('Teardrop');

        $this->listen($airbag, times: 3);
        $this->listen($other);
        // Somebody else's listening moves nothing.
        $this->listen($other, user: User::factory()->create(), times: 5);

        $artists = $this->chart('artists', 'range=this_week');
        $this->assertSame('Ash', $artists['user_id']);
        $this->assertSame('this_week', $artists['range']);
        $this->assertSame(0, $artists['offset']);
        // Radiohead, then Teardrop's performer and its album's artist — a credit each.
        $this->assertSame(3, $artists['count']);
        $this->assertSame(3, $artists['total_artist_count']);
        $this->assertSame(['artist_name' => 'Radiohead', 'listen_count' => 3], array_intersect_key($artists['artists'][0], ['artist_name' => 0, 'listen_count' => 0]));
        $this->assertSame(strtotime('2026-12-14 00:00:00 UTC'), $artists['from_ts']);
        $this->assertSame(strtotime('2026-12-21 00:00:00 UTC'), $artists['to_ts']);
        $this->assertSame(now()->getTimestamp(), $artists['last_updated']);

        // Every key the app declares is there, the MusicBrainz ids as nothing.
        $this->assertSame([
            'artist_mbids' => [],
            'artist_name' => 'Radiohead',
            'recording_mbid' => null,
            'release_mbid' => null,
            'release_name' => null,
            'track_name' => null,
            'listen_count' => 3,
        ], $artists['artists'][0]);

        $releases = $this->chart('releases', 'range=this_week');
        $this->assertSame(2, $releases['total_release_count']);
        $this->assertSame('OK Computer', $releases['releases'][0]['release_name']);
        $this->assertSame('Radiohead', $releases['releases'][0]['artist_name']);
        $this->assertSame(3, $releases['releases'][0]['listen_count']);

        $recordings = $this->chart('recordings', 'range=this_week');
        $this->assertSame(2, $recordings['total_recording_count']);
        $this->assertSame([
            'artist_mbids' => [],
            'artist_name' => 'Radiohead',
            'recording_mbid' => null,
            'release_mbid' => null,
            'release_name' => 'OK Computer',
            'track_name' => 'Airbag',
            'listen_count' => 3,
        ], $recordings['recordings'][0]);
        $this->assertSame('Teardrop', $recordings['recordings'][1]['track_name']);
    }

    public function test_an_artist_is_credited_both_ways_and_a_chapter_is_listening_but_never_a_song(): void
    {
        $owner = Artist::factory()->create(['name' => 'Various Artists']);
        $performer = Artist::factory()->create(['name' => 'Massive Attack']);
        $compilation = Collection::factory()->create(['name' => 'Trip-Hop', 'album_artist_id' => $owner->id]);
        $this->listen($this->song('Teardrop', $performer, $compilation));

        $book = Collection::factory()->create(['type' => CollectionType::Audiobook, 'name' => 'A Wizard of Earthsea', 'album_artist_id' => null]);
        $chapter = Track::factory()->create(['type' => TrackType::Audiobook, 'collection_id' => $book->id, 'name' => 'Chapter 1']);
        $this->listen($chapter, times: 4);

        // The compilation's listen is its owner's AND its performer's, as on their own pages.
        $this->assertEqualsCanonicalizing(
            ['Various Artists' => 1, 'Massive Attack' => 1],
            array_column($this->chart('artists', 'range=this_week')['artists'], 'listen_count', 'artist_name'),
        );
        $this->assertSame(['Teardrop'], array_column($this->chart('recordings', 'range=this_week')['recordings'], 'track_name'));
        $this->assertSame(['Trip-Hop'], array_column($this->chart('releases', 'range=this_week')['releases'], 'release_name'));
        // …while the chapters are listening like any other.
        $this->assertSame(5, $this->listensIn('this_week'));
    }

    public function test_an_album_with_no_album_artist_names_an_empty_one(): void
    {
        $this->listen($this->song('Untitled', album: Collection::factory()->create(['name' => 'Loose Files', 'album_artist_id' => null])));

        $this->assertSame('', $this->chart('releases', 'range=this_week')['releases'][0]['artist_name']);
    }

    public function test_a_chart_pages_through_a_total_order(): void
    {
        // Five artists tied on one listen each: only the name can order them, and it must, or
        // two pages could share an entry and lose another.
        $album = Collection::factory()->create(['album_artist_id' => null]);
        foreach (['Elbow', 'Air', 'Doves', 'Blur', 'Cake'] as $name) {
            $this->listen($this->song($name.' song', Artist::factory()->create(['name' => $name]), $album));
        }

        $names = [];
        foreach ([0, 2, 4] as $offset) {
            $page = $this->chart('artists', "range=this_week&count=2&offset={$offset}");
            $this->assertSame(5, $page['total_artist_count']);
            $this->assertSame($offset, $page['offset']);
            $names = [...$names, ...array_column($page['artists'], 'artist_name')];
        }

        $this->assertSame(['Air', 'Blur', 'Cake', 'Doves', 'Elbow'], $names);
        $this->assertSame([], $this->chart('artists', 'range=this_week&offset=5')['artists']);
    }

    public function test_each_range_covers_its_own_days_on_the_instances_calendar(): void
    {
        config(['mixtape.timezone' => 'Europe/Berlin']);
        $song = $this->song('Airbag');

        $this->listen($song, '2026-12-13 22:30:00'); // Sunday 13 Dec, 23:30 in Berlin: last week
        $this->listen($song, '2026-12-13 23:30:00'); // Monday 14 Dec, 00:30 in Berlin: this week
        $this->listen($song, '2026-11-30 23:30:00'); // 1 Dec in Berlin: this month, not November
        $this->listen($song, '2026-11-30 22:30:00'); // 30 Nov in Berlin: last month
        $this->listen($song, '2026-09-30 21:59:59'); // 30 Sep, 23:59:59 in summer time: last quarter
        $this->listen($song, '2026-09-30 22:00:00'); // 1 Oct in Berlin: this quarter, so in no window below but the year
        $this->listen($song, '2026-03-01 12:00:00'); // the first half of the year
        $this->listen($song, '2025-06-01 12:00:00'); // last year

        $this->assertSame(1, $this->listensIn('this_week'));
        $this->assertSame(1, $this->listensIn('week'));
        $this->assertSame(3, $this->listensIn('this_month'));
        $this->assertSame(1, $this->listensIn('month'));
        $this->assertSame(1, $this->listensIn('quarter'));
        $this->assertSame(1, $this->listensIn('half_yearly'));
        $this->assertSame(7, $this->listensIn('this_year'));
        $this->assertSame(1, $this->listensIn('year'));
        $this->assertSame(8, $this->listensIn('all_time'));

        // The rankings are cut by the same window as the activity.
        $this->assertSame(1, $this->chart('recordings', 'range=week')['recordings'][0]['listen_count']);
        $this->assertSame(3, $this->chart('recordings', 'range=this_month')['recordings'][0]['listen_count']);

        // …and the window is named by its local midnights: Monday 7 December, 00:00 in Berlin.
        $week = $this->chart('recordings', 'range=week');
        $this->assertSame(strtotime('2026-12-06 23:00:00 UTC'), $week['from_ts']);
        $this->assertSame(strtotime('2026-12-13 23:00:00 UTC'), $week['to_ts']);
    }

    public function test_the_activity_is_the_picked_period_one_bar_at_a_time(): void
    {
        config(['mixtape.timezone' => 'Europe/Berlin']);
        $song = $this->song('Airbag');
        $this->listen($song, '2026-12-13 23:30:00', times: 2); // Monday 14 Dec in Berlin
        $this->listen($song, '2026-12-16 10:00:00');           // Wednesday

        $week = $this->chart('listening-activity', 'range=this_week');
        $this->assertSame('this_week', $week['range']);
        $this->assertSame(strtotime('2026-12-13 23:00:00 UTC'), $week['from_ts']);
        $this->assertSame(strtotime('2026-12-20 23:00:00 UTC'), $week['to_ts']);

        // Seven days, Monday first — the days still to come drawn as zeros.
        $bars = $week['listening_activity'];
        $this->assertSame([2, 0, 1, 0, 0, 0, 0], array_column($bars, 'listen_count'));
        $this->assertSame([
            'from_ts' => strtotime('2026-12-13 23:00:00 UTC'),
            'to_ts' => strtotime('2026-12-14 22:59:59 UTC'),
            'listen_count' => 2,
            'time_range' => 'Monday 14 December 2026',
        ], $bars[0]);

        $this->assertCount(31, $this->chart('listening-activity', 'range=this_month')['listening_activity']);

        // A quarter is drawn in days, as Pano titles its chart.
        $quarter = $this->chart('listening-activity', 'range=quarter')['listening_activity'];
        $this->assertCount(92, $quarter);
        $this->assertSame('Wednesday 01 July 2026', $quarter[0]['time_range']);

        $year = $this->chart('listening-activity', 'range=this_year')['listening_activity'];
        $this->assertCount(12, $year);
        $this->assertSame('December 2026', $year[11]['time_range']);
        $this->assertSame(3, $year[11]['listen_count']);
    }

    public function test_all_time_is_every_year_from_the_first_listen_gaps_included(): void
    {
        $song = $this->song('Airbag');
        $this->listen($song, '2024-05-01 12:00:00');
        $this->listen($song, '2026-05-01 12:00:00', times: 2);

        $activity = $this->chart('listening-activity');

        // No range named is all time, as on ListenBrainz.
        $this->assertSame('all_time', $activity['range']);
        $this->assertSame(['2024', '2025', '2026'], array_column($activity['listening_activity'], 'time_range'));
        $this->assertSame([1, 0, 2], array_column($activity['listening_activity'], 'listen_count'));
        $this->assertSame(3, $this->chart('recordings')['recordings'][0]['listen_count']);
    }

    public function test_a_reader_who_never_listened_gets_empty_charts(): void
    {
        $this->assertSame([], $this->chart('artists')['artists']);
        $this->assertSame(0, $this->chart('artists')['total_artist_count']);
        $this->assertSame([0], array_column($this->chart('listening-activity')['listening_activity'], 'listen_count'));
    }

    public function test_another_accounts_name_answers_as_a_name_nobody_holds(): void
    {
        $rowan = User::factory()->create(['name' => 'Rowan']);
        $this->listen($this->song('Airbag'), user: $rowan);

        foreach (['artists', 'releases', 'recordings', 'listening-activity'] as $chart) {
            $this->read("stats/user/Rowan/{$chart}")->assertNotFound()->assertExactJson(['code' => 404, 'error' => 'Cannot find user: Rowan']);
            $this->read("stats/user/Nobody/{$chart}")->assertNotFound()->assertExactJson(['code' => 404, 'error' => 'Cannot find user: Nobody']);
            // The owner's own name, in any case, is theirs.
            $this->read("stats/user/ash/{$chart}")->assertOk();
        }
    }

    public function test_reading_needs_a_valid_token(): void
    {
        $this->getJson('/api/listenbrainz/1/stats/user/Ash/artists')->assertUnauthorized()->assertJsonPath('code', 401);
        $this->getJson('/api/listenbrainz/1/stats/user/Ash/artists', ['Authorization' => 'token mtsc_not-a-token'])->assertUnauthorized();
    }

    public function test_a_range_or_page_outside_the_protocol_is_a_400(): void
    {
        $this->read('stats/user/Ash/artists?range=fortnight')->assertStatus(400)->assertJsonPath('code', 400);
        $this->read('stats/user/Ash/listening-activity?range=fortnight')->assertStatus(400);
        $this->read('stats/user/Ash/artists?count=0')->assertStatus(400);
        $this->read('stats/user/Ash/artists?count=1001')->assertStatus(400);
        $this->read('stats/user/Ash/artists?offset=-1')->assertStatus(400);
    }
}
