<?php

namespace App\Http\Controllers\Mixes;

use App\Http\Controllers\Controller;
use App\Http\Requests\Mixes\ShuffleMixRequest;
use App\Models\Mix;
use Illuminate\Http\RedirectResponse;

/**
 * Draw a random mix again (`POST /mixes/{mix}/shuffle`): a new seed, and with it a new set of
 * songs in a new order (MixSort::rank says why one number does all of that).
 *
 * A WRITE, not a client-side shuffle, because the draw is the mix — the page, the export and a
 * guest's link all read the same seed. A reshuffle therefore changes what a shared link plays
 * too, which is the point of sharing a mix rather than a copy of it.
 *
 * Harmless on a mix in another order: the seed is stored and read by nothing but a random draw.
 * The page offers the button for random mixes only.
 */
class MixShuffleController extends Controller
{
    /**
     * Store a fresh seed and redraw the page.
     *
     * WITHOUT TOUCHING `updated_at`: the page's "updated" fact says when the mix's definition
     * last changed — its name, its rules, its order — and a redraw changes none of them. Bumping
     * it would date every press of the button as an edit.
     */
    public function __invoke(ShuffleMixRequest $request, Mix $mix): RedirectResponse
    {
        Mix::withoutTimestamps(fn () => $mix->update(['seed' => Mix::freshSeed()]));

        return to_route('mixes.show', $mix)->with([
            'message' => __('flash.mix.shuffled', ['name' => $mix->name]),
            'type' => 'success',
            'duration' => 3000,
        ]);
    }
}
