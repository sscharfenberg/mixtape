<?php

declare(strict_types=1);

namespace App\Http\Controllers\ListenBrainz;

use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateScrobbleToken;
use App\Http\Responses\ListenBrainzResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Is this token any good?" — `GET /api/listenbrainz/1/validate-token`, what a scrobbler asks when
 * the reader presses its verify button (docs/scrobbling.md).
 *
 * AN UNKNOWN TOKEN IS A 200 WITH `valid: false`, not a 401, because that is what ListenBrainz
 * answers and what the apps were written to read: Pano Scrobbler takes the absence of `user_name`
 * as "invalid token" and says so. That is also why this route does not sit behind
 * AuthenticateScrobbleToken, which refuses outright. A request with no header at all is a 400, as
 * it is there — it is a client that forgot to send one, not a token that failed.
 *
 * `user_name` is the token owner's own account name, so the app can show whose history it is
 * writing to. It names nobody else: the only account a token can reveal is the one it belongs to.
 */
class ValidateTokenController extends Controller
{
    /** Say whether the request's token works, and whose it is. */
    public function __invoke(Request $request): JsonResponse
    {
        if (trim((string) $request->header('Authorization', '')) === '') {
            return ListenBrainzResponse::error(Response::HTTP_BAD_REQUEST, 'You need to provide an Authorization token.');
        }

        $token = AuthenticateScrobbleToken::resolve($request);

        if ($token === null) {
            return response()->json(['code' => 200, 'message' => 'Token invalid.', 'valid' => false]);
        }

        AuthenticateScrobbleToken::noteUse($token);

        return response()->json([
            'code' => 200,
            'message' => 'Token valid.',
            'valid' => true,
            'user_name' => $token->user->name,
        ]);
    }
}
