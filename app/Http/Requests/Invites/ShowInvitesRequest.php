<?php

declare(strict_types=1);

namespace App\Http\Requests\Invites;

use Illuminate\Foundation\Http\FormRequest;

/**
 * May this reader open `/dashboard/invites`? An account that can mint invites — or one that still
 * owns some.
 *
 * THE SECOND HALF IS FOR AN ADMIN MADE A LISTENER AGAIN. Their outstanding invites keep working
 * until they expire, and this page is the only place they can be withdrawn; refusing it would
 * leave links creating accounts that no dashboard shows and nobody but the database can recall.
 * Such a reader sees their list without the mint button (InvitesController sends `canMint`).
 *
 * A 403 rather than the 404 the per-row requests use, because nothing here names a row: the route
 * is in the public source, and refusing it discloses only that this reader has nothing to do here.
 * The dashboard draws no way in for them, so a reader meets this refusal only by typing the URL.
 */
class ShowInvitesRequest extends FormRequest
{
    /** Whether the reader may mint invites, or owns any still on record to withdraw. */
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && ($user->canInvite() || $user->invites()->exists());
    }
}
