<?php

namespace App\Http\Controllers\Mixes;

use App\Http\Controllers\Controller;
use App\Http\Requests\Mixes\DeleteMixRequest;
use App\Models\Mix;
use Illuminate\Http\RedirectResponse;

/**
 * Delete a mix (`DELETE /mixes/{mix}`) — its rules, and every link anybody was sent to it
 * (`shares.mix_id` cascades). The page asks first, because those links cannot be put back.
 * No songs are touched: a mix never held any of its own.
 */
class MixDeleteController extends Controller
{
    /** Delete it and go back to the listing it was opened from. */
    public function __invoke(DeleteMixRequest $request, Mix $mix): RedirectResponse
    {
        $name = $mix->name;

        $mix->delete();

        return to_route('playlists')->with([
            'message' => __('flash.mix.deleted', ['name' => $name]),
            'type' => 'success',
            'duration' => 3000,
        ]);
    }
}
