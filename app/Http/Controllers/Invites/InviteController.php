<?php

declare(strict_types=1);

namespace App\Http\Controllers\Invites;

use App\Http\Controllers\Controller;
use App\Http\Requests\Invites\DestroyInviteRequest;
use App\Http\Requests\Invites\StoreInviteRequest;
use App\Models\Invite;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;

/**
 * Mint and withdraw registration invites from the browser — the dashboard's counterpart to
 * `php artisan app:invite`, for an account with the admin role.
 *
 * MINTING ANSWERS JSON, NOT A REDIRECT, and the reason is the invite's one security property: its
 * link carries the plaintext code, which is stored nowhere. A redirect would have to carry that
 * link across in the SESSION (a flash), and the session is a row in the database until the next
 * request consumes it — exactly the dump the hashed `token` exists to keep clean. JSON hands the
 * link to the page that asked and to nothing else, the same shape as minting a share link.
 *
 * WITHDRAWING IS A REDIRECT BACK, like revoking a share: the reader is on their list and expects
 * one row fewer, and the flash is the only announcement the act gets.
 */
class InviteController extends Controller
{
    /**
     * Mint an invite owned by the reader and hand back its link — the only time it is ever shown.
     *
     * The instants are raw ISO-8601, formatted by the client in the reader's locale like every
     * other date this app sends.
     */
    public function store(StoreInviteRequest $request): JsonResponse
    {
        $validated = $request->validated();

        ['invite' => $invite, 'url' => $url] = Invite::mint(
            $request->user(),
            $validated['note'],
            (int) $validated['days'],
        );

        return response()->json([
            'id' => $invite->id,
            'url' => $url,
            'validUntil' => $invite->valid_until->toIso8601String(),
        ], JsonResponse::HTTP_CREATED);
    }

    /**
     * Withdraw an invite — delete the row, after which its link registers nobody.
     *
     * Nothing else has to happen: redemption looks the code's hash up (ValidInvite,
     * CreateNewUser), so a deleted row is a link that bounces to the login page with the same
     * "invalid invite" a made-up code gets. Who may press it is the request's.
     *
     * Back to the invites page — unless that page is now closed to the reader: a former admin who
     * has just withdrawn their last invite would be sent to a 403 that swallows the flash, so they
     * land on the dashboard instead (User::mayOpenInvites is the page's own rule).
     */
    public function destroy(DestroyInviteRequest $request, Invite $invite): RedirectResponse
    {
        $invite->delete();

        $to = $request->user()->mayOpenInvites() ? back() : redirect()->route('dashboard');

        return $to->with([
            'message' => __('flash.invite.revoked'),
            'type' => 'success',
        ]);
    }
}
