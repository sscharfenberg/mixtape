<?php

namespace Tests\Feature\Scrobbling;

use App\Models\Artist;
use App\Models\Collection;
use App\Models\Genre;
use App\Models\Play;
use App\Models\ScrobbleToken;
use App\Models\Track;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The scrobble endpoint — `POST /api/listenbrainz/1/submit-listens`, as a scrobbler app on a phone
 * calls it (docs/scrobbling.md).
 *
 * What is pinned here is everything a reader would notice going wrong: listens landing in the
 * history with the device's own time, listens from other apps being dropped but COUNTED, a retry
 * never doubling a listen, a revoked phone being refused — and every answer arriving in the shape
 * ListenBrainz uses, because the app on the other end reads nothing else. The matching rules have
 * their own file (ListenMatcherTest).
 */
class SubmitListensTest extends TestCase
{
    use RefreshDatabase;

    private User $reader;

    private ScrobbleToken $token;

    private string $plaintext;

    /** A reader with one connected device, the way the dashboard leaves them. */
    protected function setUp(): void
    {
        parent::setUp();

        $this->reader = User::factory()->create();
        ['token' => $this->token, 'plaintext' => $this->plaintext] = ScrobbleToken::mint($this->reader, 'Pixel');
    }

    /** A music track, named so a listen can find it. */
    private function track(string $title, string $artist, string $album, float $duration = 200.0): Track
    {
        return Track::factory()->create([
            'name' => $title,
            // Reused by name: artists are unique by name, and two songs here may share a record.
            'artist_id' => (Artist::query()->firstWhere('name', $artist) ?? Artist::factory()->create(['name' => $artist]))->id,
            'collection_id' => (Collection::query()->firstWhere('name', $album) ?? Collection::factory()->create(['name' => $album]))->id,
            'genre_id' => Genre::factory()->create()->id,
            'duration' => $duration,
        ]);
    }

    /**
     * One listen in ListenBrainz's shape.
     *
     * @return array<string, mixed>
     */
    private function listen(string $artist, string $title, ?string $album = null, ?int $listenedAt = null, ?int $durationMs = null): array
    {
        return [
            'listened_at' => $listenedAt ?? now()->subMinute()->getTimestamp(),
            'track_metadata' => array_filter([
                'artist_name' => $artist,
                'track_name' => $title,
                'release_name' => $album,
                'additional_info' => $durationMs === null ? null : ['duration_ms' => $durationMs],
            ], fn ($value) => $value !== null),
        ];
    }

    /**
     * Send a submission the way Pano Scrobbler does: lowercase `token` scheme, JSON body.
     *
     * @param  list<array<string, mixed>>  $payload
     */
    private function submit(array $payload, string $type = 'single', ?string $token = null): TestResponse
    {
        return $this->postJson(
            '/api/listenbrainz/1/submit-listens',
            ['listen_type' => $type, 'payload' => $payload],
            ['Authorization' => 'token '.($token ?? $this->plaintext)],
        );
    }

    public function test_a_listen_of_a_song_in_the_library_lands_in_the_history_with_the_devices_time(): void
    {
        $song = $this->track('Paranoid Android', 'Radiohead', 'OK Computer');
        $heardAt = now()->subHours(3)->startOfSecond();

        $this->submit([$this->listen('Radiohead', 'Paranoid Android', 'OK Computer', $heardAt->getTimestamp())])
            ->assertOk()
            ->assertExactJson(['status' => 'ok']);

        $play = Play::query()->sole();
        $this->assertSame($this->reader->id, $play->user_id);
        $this->assertSame($song->id, $play->track_id);
        // The DEVICE's clock, not the server's: a scrobbler may report a listen hours late.
        $this->assertTrue($play->played_at->equalTo($heardAt));
        $this->assertSame(1, $this->token->fresh()->matched_count);
        $this->assertSame(0, $this->token->fresh()->unmatched_count);
    }

    public function test_a_listen_that_is_no_song_here_is_dropped_but_counted_on_the_device(): void
    {
        $this->track('Paranoid Android', 'Radiohead', 'OK Computer');

        // A radio stream, a video — what a scrobbler reports from every other app on the phone.
        $this->submit([$this->listen('Some Podcast', 'Episode 12')])
            ->assertOk()
            ->assertExactJson(['status' => 'ok']);

        $this->assertSame(0, Play::query()->count());
        $this->assertSame(0, $this->token->fresh()->matched_count);
        $this->assertSame(1, $this->token->fresh()->unmatched_count);
    }

    public function test_playing_now_is_accepted_and_stores_nothing(): void
    {
        $this->track('Paranoid Android', 'Radiohead', 'OK Computer');

        $this->submit([[
            'track_metadata' => ['artist_name' => 'Radiohead', 'track_name' => 'Paranoid Android'],
        ]], 'playing_now')->assertOk()->assertExactJson(['status' => 'ok']);

        // A song that has started is not yet a listen, and it counts on neither side.
        $this->assertSame(0, Play::query()->count());
        $this->assertSame(0, $this->token->fresh()->matched_count);
        $this->assertSame(0, $this->token->fresh()->unmatched_count);
    }

    public function test_an_import_batch_stores_every_listen_and_a_resubmission_adds_nothing(): void
    {
        $this->track('Paranoid Android', 'Radiohead', 'OK Computer');
        $this->track('Karma Police', 'Radiohead', 'OK Computer');
        $first = now()->subHours(2)->getTimestamp();
        $second = now()->subHour()->getTimestamp();

        $batch = [
            $this->listen('Radiohead', 'Paranoid Android', 'OK Computer', $first),
            $this->listen('Radiohead', 'Karma Police', 'OK Computer', $second),
            // The same song again later is a second listen, not a duplicate.
            $this->listen('Radiohead', 'Paranoid Android', 'OK Computer', $second),
            // The same listen twice in one batch is one.
            $this->listen('Radiohead', 'Karma Police', 'OK Computer', $second),
        ];

        $this->submit($batch, 'import')->assertOk();
        $this->assertSame(3, Play::query()->count());
        $this->assertSame(3, $this->token->fresh()->matched_count);

        // A scrobbler that timed out waiting for the answer sends the whole batch again.
        $this->submit($batch, 'import')->assertOk();
        $this->assertSame(3, Play::query()->count());
        $this->assertSame(3, $this->token->fresh()->matched_count);
    }

    public function test_a_listen_from_a_fast_clock_is_stored_as_reported_so_its_retry_is_still_one_listen(): void
    {
        Carbon::setTestNow(now()->startOfSecond());
        $this->track('Paranoid Android', 'Radiohead', 'OK Computer');
        $ahead = now()->addHours(5)->getTimestamp();

        $this->submit([$this->listen('Radiohead', 'Paranoid Android', 'OK Computer', $ahead)])->assertOk();

        // The answer was lost; the phone resends half a minute later. Moved to "now" each time,
        // the two would be two listens.
        Carbon::setTestNow(now()->addSeconds(30));
        $this->submit([$this->listen('Radiohead', 'Paranoid Android', 'OK Computer', $ahead)])->assertOk();

        $this->assertSame($ahead, Play::query()->sole()->played_at->getTimestamp());
    }

    public function test_a_listen_more_than_a_day_ahead_is_refused_like_a_clock_never_set(): void
    {
        $this->track('Paranoid Android', 'Radiohead', 'OK Computer');

        $this->submit([$this->listen('Radiohead', 'Paranoid Android', 'OK Computer', now()->addDays(2)->getTimestamp())])
            ->assertBadRequest()
            ->assertJsonPath('code', 400);

        $this->assertSame(0, Play::query()->count());
    }

    public function test_the_listen_is_written_to_the_tokens_owner_and_nobody_else(): void
    {
        $other = User::factory()->create();
        ['plaintext' => $theirs] = ScrobbleToken::mint($other, 'Their phone');
        $this->track('Paranoid Android', 'Radiohead', 'OK Computer');

        $this->submit([$this->listen('Radiohead', 'Paranoid Android')], token: $theirs)->assertOk();

        $this->assertSame($other->id, Play::query()->sole()->user_id);
        $this->assertSame(0, $this->token->fresh()->matched_count);
    }

    public function test_a_submission_without_a_token_is_refused_in_listenbrainz_shape(): void
    {
        $this->postJson('/api/listenbrainz/1/submit-listens', ['listen_type' => 'single', 'payload' => []])
            ->assertUnauthorized()
            ->assertExactJson(['code' => 401, 'error' => 'You need to provide an Authorization header.']);
    }

    public function test_an_unknown_token_is_refused(): void
    {
        $this->track('Paranoid Android', 'Radiohead', 'OK Computer');

        $this->submit([$this->listen('Radiohead', 'Paranoid Android')], token: 'mtsc_'.str_repeat('x', 40))
            ->assertUnauthorized()
            ->assertExactJson(['code' => 401, 'error' => 'Invalid authorization token.']);

        $this->assertSame(0, Play::query()->count());
    }

    public function test_a_revoked_device_is_refused(): void
    {
        $this->track('Paranoid Android', 'Radiohead', 'OK Computer');
        $this->token->delete();

        $this->submit([$this->listen('Radiohead', 'Paranoid Android')])->assertUnauthorized();

        $this->assertSame(0, Play::query()->count());
    }

    public function test_the_scheme_is_matched_without_regard_to_case(): void
    {
        $this->track('Paranoid Android', 'Radiohead', 'OK Computer');

        // ListenBrainz documents `Token`; Pano Scrobbler sends `token`. Both must work.
        $this->postJson(
            '/api/listenbrainz/1/submit-listens',
            ['listen_type' => 'single', 'payload' => [$this->listen('Radiohead', 'Paranoid Android')]],
            ['Authorization' => 'Token '.$this->plaintext],
        )->assertOk();

        $this->assertSame(1, Play::query()->count());
    }

    public function test_using_the_token_stamps_it_as_used(): void
    {
        $this->assertNull($this->token->fresh()->last_used_at);

        $this->submit([$this->listen('Nobody', 'Nothing')])->assertOk();

        $this->assertNotNull($this->token->fresh()->last_used_at);
    }

    public function test_a_malformed_submission_is_a_400_with_one_sentence(): void
    {
        $response = $this->submit([['track_metadata' => ['artist_name' => 'Radiohead']]]);

        $response->assertStatus(400);
        $this->assertSame(400, $response->json('code'));
        $this->assertIsString($response->json('error'));
        $this->assertNull($response->json('errors'), 'Laravel\'s own error shape is unreadable to a scrobbler.');
    }

    public function test_a_single_submission_carries_exactly_one_listen(): void
    {
        $this->track('Paranoid Android', 'Radiohead', 'OK Computer');

        $this->submit([
            $this->listen('Radiohead', 'Paranoid Android'),
            $this->listen('Radiohead', 'Paranoid Android', listenedAt: now()->subHour()->getTimestamp()),
        ])->assertStatus(400);

        $this->assertSame(0, Play::query()->count());
    }

    public function test_an_unknown_listen_type_is_refused(): void
    {
        $this->submit([$this->listen('Radiohead', 'Paranoid Android')], 'everything')->assertStatus(400);
    }

    public function test_a_listen_from_before_2002_is_refused(): void
    {
        // A clock that was never set reads 1970; that is not a listen anybody remembers.
        $this->submit([$this->listen('Radiohead', 'Paranoid Android', listenedAt: 0)])->assertStatus(400);
    }

    public function test_the_endpoint_sets_no_session_cookie(): void
    {
        // Stateless: a token admits exactly the request that carries it.
        $response = $this->submit([$this->listen('Nobody', 'Nothing')]);

        $response->assertOk();
        $this->assertSame([], $response->headers->getCookies());
    }

    public function test_an_unknown_path_under_the_endpoint_answers_json(): void
    {
        // A scrobbler asks for routes this app does not offer (its charts screen); a JSON 404 is a
        // body it can read, where an HTML error page would be a parse failure.
        $this->getJson('/api/listenbrainz/1/user/someone/listen-count', ['Authorization' => 'token '.$this->plaintext])
            ->assertNotFound()
            ->assertHeader('Content-Type', 'application/json');
    }
}
