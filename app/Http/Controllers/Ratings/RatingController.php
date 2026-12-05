<?php

declare(strict_types=1);

namespace App\Http\Controllers\Ratings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Ratings\ClearRatingRequest;
use App\Http\Requests\Ratings\RateRequest;
use App\Services\Ratings\Ratings;
use Illuminate\Http\JsonResponse;

/**
 * Give stars and take them back — the star control on a song, album or audiobook page and on Now
 * Playing.
 *
 * JSON, NOT AN INERTIA VISIT: a press on a star changes three numbers on the page, and a visit
 * would re-render the whole detail page — re-keying a table, a queue, a hero — to deliver them.
 * Both verbs answer the subject's fresh summary (App\Services\Ratings\Ratings), so the page draws
 * what the server now holds, other listeners' latest stars included, rather than its own guess.
 */
class RatingController extends Controller
{
    /** Set the reader's stars for the subject and answer its fresh summary. */
    public function update(RateRequest $request): JsonResponse
    {
        return response()->json(Ratings::rate(
            $request->user(),
            $request->subject(),
            $request->subjectId(),
            (int) $request->validated('stars'),
        ));
    }

    /** Take the reader's stars back and answer the subject's fresh summary. */
    public function destroy(ClearRatingRequest $request): JsonResponse
    {
        return response()->json(Ratings::clear($request->user(), $request->subject(), $request->subjectId()));
    }
}
