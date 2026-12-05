<?php

declare(strict_types=1);

namespace App\Http\Requests\Invites;

use App\Models\Invite;
use Illuminate\Foundation\Http\FormRequest;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Withdraw this invite" — `DELETE /invites/{invite}`, pressed from the dashboard's invites page.
 *
 * ONLY THE ACCOUNT THAT MINTED IT, and not the role: withdrawing only ever destroys a capability,
 * so an admin who has since been made a listener may still tidy up what they handed out — the
 * dangerous direction is somebody unable to recall a link, not somebody recalling one. An invite
 * minted at the shell has no owner and so is withdrawn by nobody here; the operator deletes it
 * where they made it.
 *
 * Anybody else's id answers 404 rather than 403, the rule for every per-row request on this
 * internet-facing instance: "you may not withdraw that" would confirm that the id names a real,
 * outstanding invite.
 */
class DestroyInviteRequest extends FormRequest
{
    /** Whether the signed-in reader is the account that minted this invite. */
    public function authorize(): bool
    {
        $invite = $this->route('invite');

        return $invite instanceof Invite && $invite->user_id !== null && $invite->user_id === $this->user()?->id;
    }

    /** See the class note: a 403 here would confirm that somebody's invite exists. */
    protected function failedAuthorization(): never
    {
        abort(Response::HTTP_NOT_FOUND);
    }
}
