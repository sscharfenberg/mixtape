<?php

declare(strict_types=1);

namespace App\Http\Requests\Ratings\Concerns;

use App\Enums\RatingSubject;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Is `/ratings/{subject}/{id}` naming something that can be rated?" — shared by giving stars and
 * taking them back.
 *
 * A SUBJECT-KIND CHECK, so it lives in `authorize()` (CLAUDE.md → Form Requests): the row must
 * exist AND be of the kind the URL says, so an audiobook cannot be rated through `album` nor a
 * chapter through `song`. The router has already narrowed `{subject}` to the enum's values and
 * `{id}` to a uuid.
 *
 * A miss answers 404, like a model binding that found nothing: the URL names a thing, and there is
 * no such thing of that kind.
 */
trait AuthorizesRatingSubject
{
    /** The subject kind the URL names — safe to `from()`, the route constrains it to the enum. */
    public function subject(): RatingSubject
    {
        return RatingSubject::from((string) $this->route('subject'));
    }

    /** The subject's id, as the URL carries it. */
    public function subjectId(): string
    {
        return (string) $this->route('id');
    }

    /** Whether a row of that kind exists under that id — one indexed probe. */
    public function authorize(): bool
    {
        $subject = $this->subject();

        return DB::table($subject->table())
            ->where('id', $this->subjectId())
            ->where('type', $subject->type())
            ->exists();
    }

    /** A subject that is not there, or not of that kind, is not found. */
    protected function failedAuthorization(): never
    {
        abort(Response::HTTP_NOT_FOUND);
    }
}
