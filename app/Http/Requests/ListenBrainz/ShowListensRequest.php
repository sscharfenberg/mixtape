<?php

declare(strict_types=1);

namespace App\Http\Requests\ListenBrainz;

use App\Http\Middleware\AuthenticateScrobbleToken;
use App\Http\Responses\ListenBrainzResponse;
use App\Models\ScrobbleToken;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A scrobbler reading a reader's own listening back — `GET /api/listenbrainz/1/user/{user}/…`
 * (docs/scrobbling.md → What the app can read).
 *
 * ONLY THE TOKEN'S OWN ACCOUNT. On listenbrainz.org these routes are public; here a listening
 * history is private, so the `{user}` in the path must be the account the device token belongs
 * to, and any other name answers 404 in ListenBrainz's shape — the same answer a name nobody
 * holds gets, so a token cannot be used to find out who else has an account.
 *
 * The name is compared WITHOUT REGARD TO CASE, as sign-in compares it: an account name is
 * case-insensitive here (the users table's collation), so "ash" is the account "Ash", and a
 * scrobbler that lower-cases what it was given must not be told its own account does not exist.
 */
class ShowListensRequest extends FormRequest
{
    /** The most listens one page may hold — ListenBrainz's ceiling. */
    public const int MAX_COUNT = 1000;

    /** Whether the path names the account the device token belongs to. */
    public function authorize(): bool
    {
        $token = $this->attributes->get(AuthenticateScrobbleToken::ATTRIBUTE);

        return $token instanceof ScrobbleToken
            && mb_strtolower($token->user->name) === mb_strtolower((string) $this->route('user'));
    }

    /** See the class note: anybody else's name is a user this instance does not have. */
    protected function failedAuthorization(): never
    {
        throw new HttpResponseException(
            ListenBrainzResponse::error(Response::HTTP_NOT_FOUND, 'Cannot find user: '.$this->route('user')),
        );
    }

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

    /** A refusal in ListenBrainz's shape (SubmitListensRequest says why). */
    protected function failedValidation(Validator $validator): never
    {
        throw new HttpResponseException(
            ListenBrainzResponse::error(Response::HTTP_BAD_REQUEST, (string) $validator->errors()->first()),
        );
    }
}
