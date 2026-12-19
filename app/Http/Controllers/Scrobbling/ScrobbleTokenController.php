<?php

declare(strict_types=1);

namespace App\Http\Controllers\Scrobbling;

use App\Http\Controllers\Controller;
use App\Http\Requests\Scrobbling\DestroyScrobbleTokenRequest;
use App\Http\Requests\Scrobbling\StoreScrobbleTokenRequest;
use App\Models\ScrobbleToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;

/**
 * Connect and disconnect the devices that scrobble to this account (docs/scrobbling.md).
 *
 * MINTING ANSWERS JSON, the invite's reasoning: the answer carries the only copy of the plaintext
 * token, and a redirect would have to park it in the session — a database row until the next
 * request reads it — which is exactly the copy at rest that storing only the hash avoids.
 *
 * REVOKING IS A REDIRECT BACK with a flash, like withdrawing an invite: the reader is on the list
 * and expects one row fewer. The device's next submission is refused (401), and the listens it
 * already sent stay where they are — they were real listens, and they are the reader's history.
 */
class ScrobbleTokenController extends Controller
{
    /** Mint a token for the named device and hand back its plaintext — the only time it is ever shown. */
    public function store(StoreScrobbleTokenRequest $request): JsonResponse
    {
        ['token' => $token, 'plaintext' => $plaintext] = ScrobbleToken::mint($request->user(), $request->validated('name'));

        return response()->json([
            'id' => $token->id,
            'name' => $token->name,
            'token' => $plaintext,
            'endpoint' => ScrobbleToken::endpoint(),
        ], JsonResponse::HTTP_CREATED);
    }

    /** Revoke a device's token. Who may press it is the request's. */
    public function destroy(DestroyScrobbleTokenRequest $request, ScrobbleToken $scrobbleToken): RedirectResponse
    {
        $scrobbleToken->delete();

        return back()->with([
            'message' => __('flash.scrobbleToken.revoked', ['name' => $scrobbleToken->name]),
            'type' => 'success',
        ]);
    }
}
