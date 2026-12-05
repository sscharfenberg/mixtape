<?php

namespace App\Http\Requests\Mixes\Concerns;

use App\Models\Mix;
use Symfony\Component\HttpFoundation\Response;

/**
 * Only a mix's owner may open, change, export, share or delete it (docs/mixes.md → "One
 * owner").
 *
 * ALWAYS A 404, never a 403: a mix has no collaborators, so nobody but its owner can know that a
 * given id names one, and "you may not" would confirm that it does — on an instance that is
 * reachable from the internet.
 */
trait AuthorizesMixOwnership
{
    /** Whether the routed mix is the caller's own. The binding has already resolved it. */
    public function authorize(): bool
    {
        $mix = $this->route('mix');

        return $mix instanceof Mix && $mix->user_id === $this->user()?->id;
    }

    /** Refuse as though the mix did not exist — see the trait's note. */
    protected function failedAuthorization(): never
    {
        abort(Response::HTTP_NOT_FOUND);
    }

    /** The mix being acted on, for a request whose rules depend on it (the rename's `unique`). */
    protected function editedMix(): ?Mix
    {
        $mix = $this->route('mix');

        return $mix instanceof Mix ? $mix : null;
    }
}
