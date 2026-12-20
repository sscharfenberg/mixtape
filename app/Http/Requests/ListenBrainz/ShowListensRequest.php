<?php

declare(strict_types=1);

namespace App\Http\Requests\ListenBrainz;

use App\Http\Requests\ListenBrainz\Concerns\AuthorizesTokenOwner;
use App\Http\Requests\ListenBrainz\Concerns\RefusesAsListenBrainz;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A scrobbler reading a reader's own listening back — `GET /api/listenbrainz/1/user/{user}/…`
 * (docs/scrobbling.md → What the app can read back).
 *
 * ONLY THE TOKEN'S OWN ACCOUNT ({@see AuthorizesTokenOwner}), and a refusal in ListenBrainz's
 * shape ({@see RefusesAsListenBrainz}).
 */
class ShowListensRequest extends FormRequest
{
    use AuthorizesTokenOwner;
    use RefusesAsListenBrainz;

    /** The most listens one page may hold — ListenBrainz's ceiling. */
    public const int MAX_COUNT = 1000;

    /**
     * The page's window: how many listens, and the instants it lies between (both exclusive, as
     * ListenBrainz has them).
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'count' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_COUNT],
            'max_ts' => ['nullable', 'integer', 'min:0'],
            'min_ts' => ['nullable', 'integer', 'min:0'],
        ];
    }
}
