<?php

declare(strict_types=1);

namespace App\Http\Controllers\ListenBrainz;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListenBrainz\ShowListensRequest;
use App\Models\Play;
use App\Models\Track;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

/**
 * What a scrobbler may read back about its own account (docs/scrobbling.md → What the app can read):
 * the recent listens, the total, and what is playing now.
 *
 * WHY ANSWER AT ALL, when the point of the endpoint is to receive: the app's home screen asks for
 * these, and without them it greets a reader who has just set it up with "this API may not be
 * supported by the server" — read as a failed setup. With them, its Scrobbles tab lists the
 * reader's MixTape history, the browser's listens included, which is the plainest proof on the
 * phone that what it sends arrives.
 *
 * THE OWNER'S LISTENS ONLY ({@see ShowListensRequest}) and in ListenBrainz's shapes, with every
 * field the app declares present even when null — Pano Scrobbler's parser treats a missing key as
 * a malformed answer.
 */
class UserListensController extends Controller
{
    /** How many listens a page holds when the app does not say — ListenBrainz's default. */
    private const int DEFAULT_COUNT = 25;

    /**
     * The reader's listens, newest first, inside the requested window.
     *
     * `oldest_listen_ts` is the reader's oldest listen ever, not this page's: the app pages by
     * asking for listens before the last one it holds, and stops when it reaches that instant.
     */
    public function listens(ShowListensRequest $request): JsonResponse
    {
        $userId = $request->user()->id;
        $maxTs = $request->validated('max_ts');
        $minTs = $request->validated('min_ts');
        // Paging FORWARD from `min_ts` alone takes the listens just after it, not the newest:
        // a client walking towards now would otherwise jump over everything beyond one page.
        // They are read oldest-first and turned round, so the answer is newest-first either way.
        $forward = $minTs !== null && $maxTs === null;

        $plays = $this->plays($userId)
            ->when($maxTs !== null, fn (Builder $query) => $query->where('played_at', '<', Carbon::createFromTimestampUTC((int) $maxTs)))
            ->when($minTs !== null, fn (Builder $query) => $query->where('played_at', '>', Carbon::createFromTimestampUTC((int) $minTs)))
            ->orderBy('played_at', $forward ? 'asc' : 'desc')
            ->orderBy('id', $forward ? 'asc' : 'desc')
            ->limit((int) ($request->validated('count') ?? self::DEFAULT_COUNT))
            ->get();

        if ($forward) {
            $plays = $plays->reverse()->values();
        }

        $range = Play::query()->where('user_id', $userId)->selectRaw('min(played_at) as oldest, max(played_at) as latest')->first();

        return response()->json(['payload' => [
            'count' => $plays->count(),
            'user_id' => $request->user()->name,
            'latest_listen_ts' => self::timestamp($range?->latest),
            'oldest_listen_ts' => self::timestamp($range?->oldest),
            'listens' => $plays->map(fn (Play $play): array => $this->listen($play))->all(),
        ]]);
    }

    /** How many listens the reader has — the number the app shows in its drawer. */
    public function count(ShowListensRequest $request): JsonResponse
    {
        return response()->json(['payload' => [
            'count' => Play::query()->where('user_id', $request->user()->id)->count(),
        ]]);
    }

    /**
     * What is playing now: always nothing.
     *
     * This app stores listens, not a live status — a `playing_now` submission is accepted and kept
     * nowhere — so the honest answer is an empty list, in the shape the app reads.
     */
    public function playingNow(ShowListensRequest $request): JsonResponse
    {
        return response()->json(['payload' => [
            'count' => 0,
            'user_id' => $request->user()->name,
            'playing_now' => true,
            'latest_listen_ts' => null,
            'oldest_listen_ts' => null,
            'listens' => [],
        ]]);
    }

    /**
     * The reader's plays with everything a listen's metadata is read from, eager-loaded so a page
     * of a thousand costs a handful of queries.
     *
     * @return Builder<Play>
     */
    private function plays(string $userId): Builder
    {
        return Play::query()
            ->where('user_id', $userId)
            ->with(['track.artist:id,name', 'track.collection:id,name,album_artist_id', 'track.collection.albumArtist:id,name', 'track.author:id,name']);
    }

    /**
     * One play as a ListenBrainz listen.
     *
     * The ARTIST falls back from the performer to a chapter's author to the record's album artist,
     * because the app requires a name and a chapter has no performer — and for a chapter the
     * author is the name a reader knows the book by, where the album artist may be its publisher. `inserted_at` is the
     * listening time too: this app keeps no separate arrival time, and the app only sorts by it.
     *
     * @return array<string, mixed>
     */
    private function listen(Play $play): array
    {
        /** @var Track|null $track */
        $track = $play->track;
        $seconds = $play->played_at->getTimestamp();

        return [
            'inserted_at' => $seconds,
            'listened_at' => $seconds,
            'recording_msid' => null,
            'playing_now' => false,
            'track_metadata' => [
                'artist_name' => $track?->artist?->name ?? $track?->author?->name ?? $track?->collection?->albumArtist?->name ?? '',
                'release_name' => $track?->collection?->name,
                'track_name' => $track?->name ?? '',
                'additional_info' => [
                    'duration_ms' => $track?->duration === null ? null : (int) round($track->duration * 1000),
                ],
                'mbid_mapping' => null,
            ],
        ];
    }

    /** A stored instant as Unix seconds, or null for none — the aggregate arrives as a string. */
    private static function timestamp(mixed $value): ?int
    {
        return $value === null ? null : (int) strtotime((string) $value.' UTC');
    }
}
