<?php

declare(strict_types=1);

namespace App\Http\Requests\Ratings;

use App\Http\Requests\Ratings\Concerns\AuthorizesRatingSubject;
use App\Models\Rating;
use Illuminate\Foundation\Http\FormRequest;

/**
 * "Give this {song|album|audiobook} n stars" — `PUT /ratings/{subject}/{id}` with `{ stars }`.
 *
 * Any signed-in listener may rate anything in the library (the route group supplies `auth`); what
 * is checked is that the subject exists and is of its kind (the trait) and that the stars are a
 * whole number from one to five. There is no zero: taking stars back is the DELETE, so "unrated"
 * and "rated badly" can never be confused in the average.
 */
class RateRequest extends FormRequest
{
    use AuthorizesRatingSubject;

    /**
     * The stars: a whole number within the scale the CHECK constraint also enforces.
     *
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'stars' => ['required', 'integer', 'min:'.Rating::MIN_STARS, 'max:'.Rating::MAX_STARS],
        ];
    }
}
