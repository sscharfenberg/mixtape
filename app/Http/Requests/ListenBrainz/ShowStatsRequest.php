<?php

declare(strict_types=1);

namespace App\Http\Requests\ListenBrainz;

use App\Enums\ListenBrainzRange;
use App\Http\Requests\ListenBrainz\Concerns\AuthorizesTokenOwner;
use App\Http\Requests\ListenBrainz\Concerns\RefusesAsListenBrainz;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A scrobbler reading a reader's own charts — `GET /api/listenbrainz/1/stats/user/{user}/…`
 * (docs/scrobbling.md → Charts).
 *
 * ONLY THE TOKEN'S OWN ACCOUNT ({@see AuthorizesTokenOwner}), and a refusal in ListenBrainz's
 * shape ({@see RefusesAsListenBrainz}). The period is one of ListenBrainz's ranges and defaults
 * to all time, as it does there; a chart pages with `count` and `offset`.
 */
class ShowStatsRequest extends FormRequest
{
    use AuthorizesTokenOwner;
    use RefusesAsListenBrainz;

    /** The most entries one page of a chart may hold — ListenBrainz's ceiling, as for listens. */
    public const int MAX_COUNT = ShowListensRequest::MAX_COUNT;

    /**
     * The period, and the page of the chart: how many entries, after how many.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'range' => ['nullable', Rule::enum(ListenBrainzRange::class)],
            'count' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_COUNT],
            'offset' => ['nullable', 'integer', 'min:0'],
        ];
    }

    /** The period asked for — all time when the scrobbler names none, ListenBrainz's default. */
    public function statsRange(): ListenBrainzRange
    {
        return ListenBrainzRange::from((string) ($this->validated('range') ?? ListenBrainzRange::AllTime->value));
    }
}
