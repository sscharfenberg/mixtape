<?php

namespace Tests\Feature\Scrobbling;

use App\Enums\TrackType;
use App\Models\Author;
use App\Models\Play;
use App\Models\ScrobbleToken;
use App\Models\Track;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * What a scrobbler reads back about its own account — `GET /api/listenbrainz/1/user/{name}/…`
 * (docs/scrobbling.md → What the app can read).
 *
 * Pinned: the owner's listens in the exact shape Pano Scrobbler parses (every key present, nulls
 * included — a missing key is a parse error there), the window the app pages with, and the one
 * rule that matters for privacy — a token reads its OWN account and nobody else's, answering for
 * another name exactly as for a name nobody holds.
 */
class UserListensTest extends TestCase
{
    use RefreshDatabase;

    private User $reader;

    private string $plaintext;

    /** A reader with one connected device. */
    protected function setUp(): void
    {
        parent::setUp();

        $this->reader = User::factory()->create(['name' => 'Ash']);
        $this->plaintext = ScrobbleToken::mint($this->reader, 'Pixel')['plaintext'];
    }

    /** A GET as the app sends it. */
    private function read(string $path, ?string $token = null): TestResponse
    {
        return $this->getJson('/api/listenbrainz/1/'.$path, ['Authorization' => 'token '.($token ?? $this->plaintext)]);
    }

    /** One play of a fresh track by the reader, at the given instant. */
    private function play(string $at, ?Track $track = null, ?User $user = null): Play
    {
        return Play::query()->create([
            'user_id' => ($user ?? $this->reader)->id,
            'track_id' => ($track ?? Track::factory()->create())->id,
            'played_at' => Carbon::parse($at, 'UTC'),
        ]);
    }

    public function test_the_owner_reads_their_listens_newest_first_in_the_shape_the_app_parses(): void
    {
        $track = Track::factory()->create(['name' => 'Karma Police', 'duration' => 263.4]);
        $this->play('2026-12-01 10:00:00', $track);
        $this->play('2026-12-02 10:00:00');
        $this->play('2026-12-03 10:00:00', user: User::factory()->create());

        $response = $this->read('user/Ash/listens?count=100')->assertOk();

        $response->assertJsonPath('payload.count', 2)
            ->assertJsonPath('payload.user_id', 'Ash')
            ->assertJsonPath('payload.latest_listen_ts', Carbon::parse('2026-12-02 10:00:00', 'UTC')->getTimestamp())
            ->assertJsonPath('payload.oldest_listen_ts', Carbon::parse('2026-12-01 10:00:00', 'UTC')->getTimestamp())
            ->assertJsonPath('payload.listens.1.listened_at', Carbon::parse('2026-12-01 10:00:00', 'UTC')->getTimestamp())
            ->assertJsonPath('payload.listens.1.track_metadata.track_name', 'Karma Police')
            ->assertJsonPath('payload.listens.1.track_metadata.artist_name', $track->artist->name)
            ->assertJsonPath('payload.listens.1.track_metadata.release_name', $track->collection->name)
            ->assertJsonPath('payload.listens.1.track_metadata.additional_info.duration_ms', 263400);

        // Keys the app declares are there even when they hold nothing.
        $listen = $response->json('payload.listens.0');
        foreach (['inserted_at', 'listened_at', 'recording_msid', 'playing_now', 'track_metadata'] as $key) {
            $this->assertArrayHasKey($key, $listen);
        }
        $this->assertArrayHasKey('mbid_mapping', $listen['track_metadata']);
    }

    public function test_the_window_pages_backwards_in_time(): void
    {
        foreach (['2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04'] as $day) {
            $this->play($day.' 12:00:00');
        }

        $before = Carbon::parse('2026-12-04 12:00:00', 'UTC')->getTimestamp();
        $after = Carbon::parse('2026-12-01 12:00:00', 'UTC')->getTimestamp();

        $listens = $this->read("user/Ash/listens?count=1&max_ts={$before}")->assertOk()->json('payload.listens');
        $this->assertCount(1, $listens);
        $this->assertSame(Carbon::parse('2026-12-03 12:00:00', 'UTC')->getTimestamp(), $listens[0]['listened_at']);

        $this->read("user/Ash/listens?max_ts={$before}&min_ts={$after}")->assertJsonPath('payload.count', 2);
    }

    public function test_a_chapter_is_credited_to_its_author(): void
    {
        $chapter = Track::factory()->create([
            'type' => TrackType::Audiobook,
            'artist_id' => null,
            'author_id' => Author::factory()->create(['name' => 'Ursula K. Le Guin'])->id,
        ]);
        $this->play('2026-12-01 10:00:00', $chapter);

        $this->read('user/Ash/listens')->assertJsonPath('payload.listens.0.track_metadata.artist_name', 'Ursula K. Le Guin');
    }

    public function test_the_count_is_the_owners_total(): void
    {
        $this->play('2026-12-01 10:00:00');
        $this->play('2026-12-02 10:00:00');
        $this->play('2026-12-02 10:00:00', user: User::factory()->create());

        $this->read('user/Ash/listen-count')->assertOk()->assertExactJson(['payload' => ['count' => 2]]);
    }

    public function test_nothing_is_ever_playing_now(): void
    {
        $this->read('user/Ash/playing-now')
            ->assertOk()
            ->assertJsonPath('payload.count', 0)
            ->assertJsonPath('payload.playing_now', true)
            ->assertJsonPath('payload.listens', []);
    }

    public function test_another_accounts_name_answers_as_a_name_nobody_holds(): void
    {
        User::factory()->create(['name' => 'Rowan']);
        $this->play('2026-12-01 10:00:00', user: User::query()->firstWhere('name', 'Rowan'));

        foreach (['listens', 'listen-count', 'playing-now'] as $what) {
            $this->read("user/Rowan/{$what}")->assertNotFound()->assertExactJson(['code' => 404, 'error' => 'Cannot find user: Rowan']);
            $this->read("user/Nobody/{$what}")->assertNotFound()->assertExactJson(['code' => 404, 'error' => 'Cannot find user: Nobody']);
        }
    }

    public function test_reading_needs_a_valid_token(): void
    {
        $this->getJson('/api/listenbrainz/1/user/Ash/listens')->assertUnauthorized()->assertJsonPath('code', 401);
        $this->read('user/Ash/listens', 'mtsc_not-a-token')->assertUnauthorized();
    }

    public function test_a_count_outside_the_range_is_a_400(): void
    {
        $this->read('user/Ash/listens?count=0')->assertStatus(400)->assertJsonPath('code', 400);
        $this->read('user/Ash/listens?count=1001')->assertStatus(400);
    }

    public function test_a_name_holding_a_slash_still_reaches_its_owner(): void
    {
        $this->reader->forceFill(['name' => 'AC/DC fan'])->save();

        $this->read('user/AC/DC fan/listen-count')->assertOk()->assertJsonPath('payload.count', 0);
    }

    public function test_paging_forward_from_min_ts_takes_the_listens_just_after_it(): void
    {
        foreach (['2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04'] as $day) {
            $this->play($day.' 12:00:00');
        }

        $after = Carbon::parse('2026-12-01 12:00:00', 'UTC')->getTimestamp();

        // The two right after the cursor, not the newest two — still answered newest first.
        $listens = $this->read("user/Ash/listens?count=2&min_ts={$after}")->assertOk()->json('payload.listens');
        $this->assertSame(
            [Carbon::parse('2026-12-03 12:00:00', 'UTC')->getTimestamp(), Carbon::parse('2026-12-02 12:00:00', 'UTC')->getTimestamp()],
            array_column($listens, 'listened_at'),
        );
    }

    public function test_the_owners_name_is_matched_without_regard_to_case(): void
    {
        // An account name is case-insensitive here, as sign-in treats it.
        $this->play('2026-12-01 10:00:00');

        $this->read('user/ash/listens')->assertOk()->assertJsonPath('payload.count', 1);
        $this->read('user/ASH/listen-count')->assertOk()->assertJsonPath('payload.count', 1);
    }
}
