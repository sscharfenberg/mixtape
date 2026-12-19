<?php

declare(strict_types=1);

namespace App\Http\Requests\ListenBrainz;

use App\Http\Responses\ListenBrainzResponse;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * One submission from a scrobbler — `POST /api/listenbrainz/1/submit-listens`, in the body
 * ListenBrainz defined (docs/scrobbling.md → The protocol).
 *
 * THREE LISTEN TYPES, as ListenBrainz has them: `single` is a song just heard, `import` a batch a
 * scrobbler cached while it was offline (up to {@see MAX_LISTENS}), and `playing_now` a song that
 * has only just started — accepted, because every scrobbler sends it, and stored nowhere, because
 * a song that has started is not yet a listen.
 *
 * WHO MAY SUBMIT IS NOT DECIDED HERE: the device token was checked by AuthenticateScrobbleToken
 * before this class was built, so there is no subject to guard and `authorize()` has nothing to add.
 *
 * A REFUSAL IS A 400 IN LISTENBRAINZ'S SHAPE, not Laravel's 422: the app on the other end parses
 * `{"code", "error"}` and nothing else, and a body it cannot read is shown to the reader as a parse
 * failure rather than as the reason (ListenBrainzResponse).
 */
class SubmitListensRequest extends FormRequest
{
    /** The most listens one request may carry — ListenBrainz's own ceiling, which scrobblers batch to. */
    public const int MAX_LISTENS = 1000;

    /**
     * The earliest instant a listen may claim — ListenBrainz's floor, 2002-10-01.
     *
     * Before it, a timestamp is a clock that was never set, not a listen anybody remembers.
     */
    public const int EARLIEST = 1033410600;

    /**
     * How far AHEAD of the server's clock a listen may claim to be, in seconds — a day.
     *
     * A phone's clock runs a little fast, or a whole time zone off when its zone is set wrong, and
     * those listens are real. Within the day they are stored AS REPORTED, never moved to "now":
     * the instant is half of what makes a resent listen recognisable as the same one, and "now"
     * differs on every retry. Further ahead is a clock that is simply wrong, and is refused like
     * one that was never set.
     */
    public const int FUTURE_TOLERANCE = 86_400;

    /** How long a reported name may be. Generous: a classical title runs long, and the matcher only compares. */
    private const int NAME_MAX = 1024;

    /**
     * The submission's shape.
     *
     * The single kinds carry exactly one listen, as ListenBrainz requires. `listened_at` is required
     * of everything except `playing_now`, which has no time of listening yet; the length may arrive
     * as `duration_ms` or as whole seconds in `duration` — the spec allows both.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $type = $this->input('listen_type');

        return [
            'listen_type' => ['required', 'string', Rule::in(['single', 'playing_now', 'import'])],
            'payload' => ['required', 'array', 'min:1', $type === 'import' ? 'max:'.self::MAX_LISTENS : 'max:1'],
            'payload.*' => ['required', 'array'],
            'payload.*.listened_at' => [
                Rule::excludeIf($type === 'playing_now'),
                'required',
                'integer',
                'min:'.self::EARLIEST,
                'max:'.(now()->getTimestamp() + self::FUTURE_TOLERANCE),
            ],
            'payload.*.track_metadata' => ['required', 'array'],
            'payload.*.track_metadata.artist_name' => ['required', 'string', 'max:'.self::NAME_MAX],
            'payload.*.track_metadata.track_name' => ['required', 'string', 'max:'.self::NAME_MAX],
            'payload.*.track_metadata.release_name' => ['nullable', 'string', 'max:'.self::NAME_MAX],
            'payload.*.track_metadata.additional_info' => ['nullable', 'array'],
            'payload.*.track_metadata.additional_info.duration_ms' => ['nullable', 'integer', 'min:0'],
            'payload.*.track_metadata.additional_info.duration' => ['nullable', 'integer', 'min:0'],
        ];
    }

    /**
     * Answer a refusal the way ListenBrainz does — one sentence, status 400.
     *
     * The FIRST message only: a scrobbler shows one line, and a batch of a thousand listens with the
     * same fault would otherwise send a thousand copies of it.
     */
    protected function failedValidation(Validator $validator): never
    {
        throw new HttpResponseException(
            ListenBrainzResponse::error(Response::HTTP_BAD_REQUEST, (string) $validator->errors()->first()),
        );
    }

    /** Whether this is a `playing_now` notice — a song started, not yet a listen. */
    public function isPlayingNow(): bool
    {
        return $this->validated('listen_type') === 'playing_now';
    }

    /**
     * The submission's listens, flattened into what the matcher and the `plays` row need.
     *
     * `playedAt` is exactly the reported instant — a listen slightly in the future included (see
     * {@see FUTURE_TOLERANCE}) — so the same listen sent twice carries the same instant twice.
     *
     * @return list<array{artist: string, title: string, album: ?string, durationMs: ?int, playedAt: CarbonImmutable}>
     */
    public function listens(): array
    {
        $listens = [];

        foreach ($this->validated('payload') as $listen) {
            $metadata = $listen['track_metadata'];
            $info = $metadata['additional_info'] ?? [];
            $durationMs = $info['duration_ms'] ?? (isset($info['duration']) ? $info['duration'] * 1000 : null);
            $playedAt = CarbonImmutable::createFromTimestampUTC((int) $listen['listened_at']);

            $listens[] = [
                'artist' => $metadata['artist_name'],
                'title' => $metadata['track_name'],
                'album' => $metadata['release_name'] ?? null,
                'durationMs' => $durationMs === null ? null : (int) $durationMs,
                'playedAt' => $playedAt,
            ];
        }

        return $listens;
    }
}
