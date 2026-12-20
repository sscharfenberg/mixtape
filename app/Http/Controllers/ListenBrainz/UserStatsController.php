<?php

declare(strict_types=1);

namespace App\Http\Controllers\ListenBrainz;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListenBrainz\ShowStatsRequest;
use App\Models\Track;
use App\Services\History\ListeningRankings;
use App\Services\Scrobbling\ListeningStats;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;

/**
 * A scrobbler's charts for its own account (docs/scrobbling.md → Charts): the artists, albums and
 * songs heard most in a period, and how much was listened to across it.
 *
 * WHY ANSWER AT ALL: the app's Charts screen asks for all four, and a route it cannot read greets
 * the reader with "this API may not be supported by the server" on every tab. With them, the
 * phone shows the reader's MixTape listening — the browser's listens included — by period.
 *
 * THE YEAR PAGE'S RANKINGS (App\Services\History\ListeningRankings) over the window the range names
 * (App\Services\Scrobbling\ListeningStats), so Pano's "this year" and `/history/year` list the same
 * names in the same order. That carries the app's definitions with it: an artist is credited as
 * performer and album artist both, a chapter is never a song, and a tie is broken by name and id,
 * which is what lets the app page through a chart with an offset.
 *
 * IN LISTENBRAINZ'S SHAPES, with every key Pano Scrobbler declares present even when it holds
 * nothing — MusicBrainz ids above all, which this library does not keep — as the listens are.
 */
class UserStatsController extends Controller
{
    /** How many entries a page holds when the app does not say — ListenBrainz's default. */
    private const int DEFAULT_COUNT = 25;

    /** The artists heard most, credited the app's way. */
    public function artists(ShowStatsRequest $request): JsonResponse
    {
        $stats = ListeningStats::for($request->user(), $request->statsRange());

        return $this->chart(
            $request,
            $stats,
            'artists',
            'total_artist_count',
            ListeningRankings::artists($stats->user, $stats->window()),
            fn (Collection $rows): array => $rows->map(fn (object $row): array => self::entry(
                artist: (string) $row->name,
                listens: (int) $row->plays,
            ))->all(),
        );
    }

    /**
     * The albums heard most, with who each one is by.
     *
     * The app requires an artist on every album, so a record with no album artist gets an empty
     * one rather than a guess at its performers.
     */
    public function releases(ShowStatsRequest $request): JsonResponse
    {
        $stats = ListeningStats::for($request->user(), $request->statsRange());

        return $this->chart(
            $request,
            $stats,
            'releases',
            'total_release_count',
            ListeningRankings::albums($stats->user, $stats->window()),
            fn (Collection $rows): array => $rows->map(fn (object $row): array => self::entry(
                artist: (string) ($row->artist ?? ''),
                listens: (int) $row->plays,
                release: (string) $row->name,
            ))->all(),
        );
    }

    /**
     * The songs heard most, each with its artist and album.
     *
     * The artist is the performer, then the record's album artist, as a listen names it — read for
     * the page's songs in one query rather than by widening every group of the ranking.
     */
    public function recordings(ShowStatsRequest $request): JsonResponse
    {
        $stats = ListeningStats::for($request->user(), $request->statsRange());

        return $this->chart(
            $request,
            $stats,
            'recordings',
            'total_recording_count',
            ListeningRankings::songs($stats->user, $stats->window()),
            function (Collection $rows): array {
                $tracks = Track::query()
                    ->whereIn('tracks.id', $rows->pluck('id'))
                    ->with(['artist:id,name', 'collection:id,name,album_artist_id', 'collection.albumArtist:id,name'])
                    ->get(['id', 'artist_id', 'collection_id'])
                    ->keyBy('id');

                return $rows->map(function (object $row) use ($tracks): array {
                    /** @var Track|null $track */
                    $track = $tracks->get($row->id);

                    return self::entry(
                        artist: $track?->artist?->name ?? $track?->collection?->albumArtist?->name ?? '',
                        listens: (int) $row->plays,
                        release: $track?->collection?->name,
                        track: (string) $row->name,
                    );
                })->all();
            },
        );
    }

    /**
     * How much the reader listened across the period, one bar at a time — the picked period alone
     * (App\Enums\ListenBrainzRange says why not the period before it as well).
     */
    public function listeningActivity(ShowStatsRequest $request): JsonResponse
    {
        $stats = ListeningStats::for($request->user(), $request->statsRange());

        return response()->json(['payload' => [
            'user_id' => $request->user()->name,
            'listening_activity' => $stats->activity(),
            'from_ts' => $stats->fromTimestamp(),
            'to_ts' => $stats->untilTimestamp(),
            'range' => $stats->range->value,
            'last_updated' => now()->getTimestamp(),
        ]]);
    }

    /**
     * One page of a ranking, with the total it is a page of, in the payload every chart shares.
     *
     * `last_updated` is now: ListenBrainz precomputes its charts and says when, and these are
     * worked out for the request.
     *
     * @param  string  $key  the list's name in the payload — ListenBrainz names it per chart
     * @param  string  $totalKey  the total's name in the payload, likewise
     * @param  Closure(Collection<int, object>): list<array<string, mixed>>  $entries  the page's rows as chart entries
     */
    private function chart(ShowStatsRequest $request, ListeningStats $stats, string $key, string $totalKey, Builder $ranking, Closure $entries): JsonResponse
    {
        $offset = (int) ($request->validated('offset') ?? 0);
        $total = ListeningRankings::size($ranking);
        $rows = $ranking->offset($offset)->limit((int) ($request->validated('count') ?? self::DEFAULT_COUNT))->get();

        return response()->json(['payload' => [
            'user_id' => $request->user()->name,
            $key => $entries($rows),
            'count' => $rows->count(),
            $totalKey => $total,
            'offset' => $offset,
            'range' => $stats->range->value,
            'from_ts' => $stats->fromTimestamp(),
            'to_ts' => $stats->untilTimestamp(),
            'last_updated' => now()->getTimestamp(),
        ]]);
    }

    /**
     * One chart entry, with every key the app declares — the MusicBrainz ids as nothing, since the
     * library keeps none, and the release and track names only where the chart has them.
     *
     * @return array<string, mixed>
     */
    private static function entry(string $artist, int $listens, ?string $release = null, ?string $track = null): array
    {
        return [
            'artist_mbids' => [],
            'artist_name' => $artist,
            'recording_mbid' => null,
            'release_mbid' => null,
            'release_name' => $release,
            'track_name' => $track,
            'listen_count' => $listens,
        ];
    }
}
