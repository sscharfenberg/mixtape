<?php

declare(strict_types=1);

namespace App\Http\Requests\Scrobbling;

use App\Models\ScrobbleToken;
use Illuminate\Foundation\Http\FormRequest;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Disconnect this device" — `DELETE /scrobble-tokens/{scrobbleToken}`, from the dashboard.
 *
 * ONLY THE TOKEN'S OWNER, and anybody else's id answers 404 rather than 403: on an internet-facing
 * instance, "you may not revoke that" would confirm that the id names somebody's device.
 */
class DestroyScrobbleTokenRequest extends FormRequest
{
    /** Whether the signed-in reader is the account this token writes to. */
    public function authorize(): bool
    {
        $token = $this->route('scrobbleToken');

        return $token instanceof ScrobbleToken && $token->user_id === $this->user()?->id;
    }

    /** See the class note: a 403 here would confirm that somebody's token exists. */
    protected function failedAuthorization(): never
    {
        abort(Response::HTTP_NOT_FOUND);
    }
}
