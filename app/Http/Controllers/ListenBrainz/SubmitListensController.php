<?php

declare(strict_types=1);

namespace App\Http\Controllers\ListenBrainz;

use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateScrobbleToken;
use App\Http\Requests\ListenBrainz\SubmitListensRequest;
use App\Http\Responses\ListenBrainzResponse;
use App\Models\Play;
use App\Models\ScrobbleToken;
use App\Services\Scrobbling\ListenMatcher;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Record listens a scrobbler reports from another player — `POST /api/listenbrainz/1/submit-listens`
 * (docs/scrobbling.md). What a phone playing the synced library hears ends up in the same `plays`
 * rows the browser's player writes, so the history, the year in listening, the play counts and
 * the mixes built on them all see it.
 *
 * ONLY WHAT MATCHES A FILE HERE IS KEPT ({@see ListenMatcher}). A scrobbler reports every app's
 * music — a radio stream, a video — and those are not this library's to count. They are dropped,
 * and COUNTED on the device's token, so the dashboard can show a reader whose setup talks to the
 * server but matches nothing that something is wrong, instead of an empty history and no reason.
 *
 * THE ANSWER IS OK EITHER WAY. An unmatched listen is not an error the app could do anything about,
 * and a refusal would have it retry the same listen forever.
 *
 * A RESUBMITTED LISTEN IS RECOGNISED, unlike the browser's beacon, which never repeats itself. A
 * scrobbler that timed out waiting for this answer sends the same batch again, with the same
 * `listened_at` — and one reader cannot hear one file twice in the same second. So a listen whose
 * (track, instant) this reader already has is skipped, inside the batch and against what is
 * stored, and counted nowhere: it was counted the first time.
 *
 * THE CHECK AND THE WRITE ARE ONE STEP PER DEVICE: both run in a transaction that first locks the
 * token's row. A retry can arrive while the request it repeats is still inserting a thousand
 * listens, and without the lock both would look before either had written, find nothing, and
 * store every listen twice. The lock is the token's rather than a unique index on `plays`,
 * because the browser's beacon writes there too and has never promised one row per second.
 *
 * `played_at` IS THE DEVICE'S CLOCK here, where the browser's beacon uses the server's. The
 * browser reports live; a scrobbler may report a listen hours later from its offline cache, and
 * only the device knows when it happened (SubmitListensRequest refuses one more than a day ahead).
 */
class SubmitListensController extends Controller
{
    /** Match, de-duplicate and store the submission's listens, and count both outcomes on the token. */
    public function __invoke(SubmitListensRequest $request, ListenMatcher $matcher): JsonResponse
    {
        if ($request->isPlayingNow()) {
            return ListenBrainzResponse::ok();
        }

        /** @var ScrobbleToken $token */
        $token = $request->attributes->get(AuthenticateScrobbleToken::ATTRIBUTE);
        $userId = $token->user_id;

        $plays = [];
        $unmatched = 0;

        foreach ($request->listens() as $listen) {
            $trackId = $matcher->match($listen['artist'], $listen['title'], $listen['album'], $listen['durationMs']);

            if ($trackId === null) {
                $unmatched++;

                continue;
            }

            // Keyed by what makes a listen the same listen, so a batch that repeats one collapses here.
            $plays[$this->key($trackId, $listen['playedAt'])] = ['track_id' => $trackId, 'played_at' => $listen['playedAt']];
        }

        DB::transaction(function () use ($plays, $userId, $token, $unmatched): void {
            ScrobbleToken::query()->whereKey($token->id)->lockForUpdate()->first();

            $fresh = array_diff_key($plays, $this->alreadyStored($userId, $plays));

            Play::query()->insert(array_values(array_map(fn (array $play): array => [
                'id' => (new Play)->newUniqueId(),
                'user_id' => $userId,
                'track_id' => $play['track_id'],
                'played_at' => $play['played_at'],
            ], $fresh)));

            ScrobbleToken::query()->whereKey($token->id)->incrementEach([
                'matched_count' => count($fresh),
                'unmatched_count' => $unmatched,
            ]);
        });

        return ListenBrainzResponse::ok();
    }

    /**
     * Which of these listens this reader already has — keyed like {@see key}, so the caller can
     * subtract them.
     *
     * ONE QUERY for the whole batch rather than one per listen: an offline cache can flush a
     * thousand at once. It may return a few rows that pair one listen's track with another's
     * instant; the key comparison discards them.
     *
     * @param  array<string, array{track_id: string, played_at: CarbonImmutable}>  $plays
     * @return array<string, true>
     */
    private function alreadyStored(string $userId, array $plays): array
    {
        if ($plays === []) {
            return [];
        }

        return Play::query()
            ->where('user_id', $userId)
            ->whereIn('track_id', array_unique(array_column($plays, 'track_id')))
            ->whereIn('played_at', array_map(fn (array $play): CarbonImmutable => $play['played_at'], array_values($plays)))
            ->get(['track_id', 'played_at'])
            ->mapWithKeys(fn (Play $play): array => [$this->key($play->track_id, CarbonImmutable::parse($play->played_at)) => true])
            ->all();
    }

    /** What makes two listens the same one: the same file at the same second. */
    private function key(string $trackId, CarbonImmutable $playedAt): string
    {
        return $trackId.'@'.$playedAt->getTimestamp();
    }
}
