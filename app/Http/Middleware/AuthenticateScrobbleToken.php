<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Responses\ListenBrainzResponse;
use App\Models\ScrobbleToken;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admit a scrobbler by its device token (docs/scrobbling.md) — `Authorization: Token …`, the
 * header ListenBrainz defined and every scrobbler app sends.
 *
 * NOT A GUARD AND NOT A SESSION. The endpoint lives in the stateless `api` group, so nothing here
 * reads or writes a cookie: a token admits exactly the request that carries it, and a request
 * without one is refused before any controller runs. The owner is handed on through the request's
 * user resolver, so a controller asks `$request->user()` as it would anywhere else.
 *
 * `last_used_at` is written on every admitted request, which is what turns "never used" into a
 * date on the dashboard the moment the app's own "verify" button is pressed — the first sign a
 * reader gets that the setup worked.
 */
final class AuthenticateScrobbleToken
{
    /** Where the admitted token rides on the request, for the controller to count its listens against. */
    public const string ATTRIBUTE = 'scrobbleToken';

    /**
     * Refuse the request without a working token; otherwise note the use and pass it on.
     *
     * The two refusals word themselves as ListenBrainz does, so an app that shows the server's
     * sentence shows one that names the actual problem.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (trim((string) $request->header('Authorization', '')) === '') {
            return ListenBrainzResponse::error(Response::HTTP_UNAUTHORIZED, 'You need to provide an Authorization header.');
        }

        $token = self::resolve($request);

        if ($token === null) {
            return ListenBrainzResponse::error(Response::HTTP_UNAUTHORIZED, 'Invalid authorization token.');
        }

        self::noteUse($token);

        $request->attributes->set(self::ATTRIBUTE, $token);
        $request->setUserResolver(fn () => $token->user);

        return $next($request);
    }

    /**
     * The token this request's `Authorization` header names, or null for none.
     *
     * The scheme is matched without regard to case: ListenBrainz documents `Token`, and Pano
     * Scrobbler sends `token`. Shared with the validate endpoint, which answers an unknown token
     * with `valid: false` rather than a refusal and so cannot sit behind this middleware.
     */
    public static function resolve(Request $request): ?ScrobbleToken
    {
        $header = (string) $request->header('Authorization', '');

        if (preg_match('/^\s*token\s+(\S+)\s*$/i', $header, $matches) !== 1) {
            return null;
        }

        return ScrobbleToken::findByPlaintext($matches[1]);
    }

    /** Stamp the token as used now — what the dashboard's "last used" reads. */
    public static function noteUse(ScrobbleToken $token): void
    {
        $token->forceFill(['last_used_at' => now()])->save();
    }
}
