<?php

declare(strict_types=1);

namespace App\Http\Requests\ListenBrainz\Concerns;

use App\Http\Middleware\AuthenticateScrobbleToken;
use App\Http\Responses\ListenBrainzResponse;
use App\Models\ScrobbleToken;
use Illuminate\Http\Exceptions\HttpResponseException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Only the device token's own account may be read through `…/user/{user}/…`
 * (docs/scrobbling.md → What the app can read back).
 *
 * ON LISTENBRAINZ THESE ROUTES ARE PUBLIC; here a listening history is private, so the `{user}`
 * in the path must be the account the token belongs to, and any other name answers 404 in
 * ListenBrainz's shape — the same answer a name nobody holds gets, so a token cannot be used to
 * find out who else has an account.
 *
 * The name is compared WITHOUT REGARD TO CASE, as sign-in compares it: an account name is
 * case-insensitive here (the users table's collation), so "ash" is the account "Ash", and a
 * scrobbler that lower-cases what it was given must not be told its own account does not exist.
 */
trait AuthorizesTokenOwner
{
    /** Whether the path names the account the device token belongs to. */
    public function authorize(): bool
    {
        $token = $this->attributes->get(AuthenticateScrobbleToken::ATTRIBUTE);

        return $token instanceof ScrobbleToken
            && mb_strtolower($token->user->name) === mb_strtolower((string) $this->route('user'));
    }

    /** See the trait's note: anybody else's name is a user this instance does not have. */
    protected function failedAuthorization(): never
    {
        throw new HttpResponseException(
            ListenBrainzResponse::error(Response::HTTP_NOT_FOUND, 'Cannot find user: '.$this->route('user')),
        );
    }
}
