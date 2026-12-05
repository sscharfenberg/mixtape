<?php

declare(strict_types=1);

namespace App\Http\Requests\Ratings;

use App\Http\Requests\Ratings\Concerns\AuthorizesRatingSubject;
use Illuminate\Foundation\Http\FormRequest;

/**
 * "Take my stars back" — `DELETE /ratings/{subject}/{id}`. Only the subject check: a reader can
 * only ever clear their OWN rating, because the controller deletes by their id and nothing else.
 */
class ClearRatingRequest extends FormRequest
{
    use AuthorizesRatingSubject;
}
