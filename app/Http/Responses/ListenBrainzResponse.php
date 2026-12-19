<?php

declare(strict_types=1);

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;

/**
 * The bodies the scrobble endpoint answers with, in ListenBrainz's own shapes (docs/scrobbling.md).
 *
 * A scrobbler app was written against listenbrainz.org, not against this app, so every answer —
 * success and failure — has to be one that app already understands: `{"status": "ok"}` after a
 * submission, and `{"code": …, "error": …}` for anything refused. Laravel's own error JSON
 * (`message`, `errors`) would reach the app as a body it cannot read, and the reader would see a
 * cryptic parse failure instead of the reason.
 */
final class ListenBrainzResponse
{
    /** What a successful submission answers — the one body a scrobbler checks for. */
    public static function ok(): JsonResponse
    {
        return response()->json(['status' => 'ok']);
    }

    /** A refusal: the status repeated in the body, and one sentence saying why. */
    public static function error(int $status, string $message): JsonResponse
    {
        return response()->json(['code' => $status, 'error' => $message], $status);
    }
}
