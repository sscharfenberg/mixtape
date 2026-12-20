<?php

declare(strict_types=1);

namespace App\Http\Requests\ListenBrainz\Concerns;

use App\Http\Responses\ListenBrainzResponse;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Exceptions\HttpResponseException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A refusal from the scrobble endpoint is a 400 in ListenBrainz's shape, not Laravel's 422: the
 * app on the other end parses `{"code", "error"}` and nothing else, and a body it cannot read is
 * shown to the reader as a parse failure rather than as the reason (ListenBrainzResponse).
 */
trait RefusesAsListenBrainz
{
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
}
