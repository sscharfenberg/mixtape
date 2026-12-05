<?php

namespace App\Http\Controllers\Playlists;

use App\Http\Controllers\Controller;
use App\Http\Requests\Playlists\DeletePlaylistTrackRequest;
use App\Models\Playlist;
use App\Models\PlaylistTrack;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

/**
 * Take one entry out of a playlist, and close the gap it leaves behind.
 *
 * `position` IS CONTIGUOUS AND MUST STAY SO — PlaylistTrack's own docblock states it, the
 * reorder renumbers from zero to keep it, and the export sorts on it. Deleting row 4 of nine
 * would otherwise leave 0,1,2,3,5,6,7,8: everything still reads in the right ORDER, so
 * nothing looks wrong, and the next drag renumbers it silently. What breaks meanwhile is
 * anything that treats a position as an index — which is why this is fixed here rather than
 * left for the next reorder to tidy.
 *
 * ONE STATEMENT DOES IT, not a renumber of the whole list. Because the column is contiguous,
 * removing the row at P means every row above P moves down exactly one, so a single
 * conditional decrement is both the smallest write and the one that cannot half-finish. The
 * reorder's row-by-row loop exists because it applies an arbitrary new order; this only ever
 * closes one gap.
 *
 * UNDER A LOCK ON THE PLAYLIST ROW, because a playlist can have several editors
 * (docs/playlists.md → "Editing together"). The decrement is relative, so it is only right
 * against the position the entry holds at the moment of the write — and the copy route binding
 * loaded is older than that: another editor's removal, a reorder or an append can commit in
 * between, and a decrement working from the stale number leaves a gap or two rows on one
 * position behind. So the transaction first takes the same row lock PlaylistAdditions::append
 * and the reorder take, then reads the position afresh, and only then deletes and closes the
 * gap. Every write to a playlist's running order queues behind that one lock, so none of them
 * can interleave with this.
 *
 * THE PLAYLIST'S `updated_at` MOVES ON THE DELETE ITSELF, with nothing to do here: Eloquent
 * touches owners on delete as well as on save, and PlaylistTrack names `playlist` in
 * `$touches`. The decrement afterwards is a query-builder write and fires no events — it does
 * not need to, since the touch has already happened in this same request. (The reorder has to
 * `touch()` by hand precisely because it has no model delete to ride on.)
 */
class PlaylistTrackDeleteController extends Controller
{
    /**
     * Remove the entry and close its gap, then say which track went.
     *
     * The track's name is read before the row goes, because the flash names it. The POSITION is
     * not taken from the bound model but re-read inside the transaction, under the playlist's
     * lock — see the class note on why the bound copy can be stale. An entry another editor
     * already removed has no position left to read and nothing to close, so the write is
     * skipped; the reader still sees it gone, which is what they asked for.
     */
    public function __invoke(DeletePlaylistTrackRequest $request, Playlist $playlist, PlaylistTrack $entry): RedirectResponse
    {
        $name = $entry->track?->name ?? '';

        DB::transaction(function () use ($entry, $playlist): void {
            Playlist::query()->whereKey($playlist->id)->lockForUpdate()->first();

            $position = PlaylistTrack::query()->whereKey($entry->id)->value('position');

            if ($position === null) {
                return;
            }

            $entry->delete();

            PlaylistTrack::query()
                ->where('playlist_id', $playlist->id)
                ->where('position', '>', $position)
                ->decrement('position');
        });

        /*
         * IT SAYS SO, even though the row visibly disappears — and that is the difference
         * between this and a reorder, which flashes nothing. A drag can be dragged back; this
         * is a destructive act with no dialog in front of it (DeletePlaylistTrackRequest says
         * why), so the one moment it can be noticed is the moment it happens. The message
         * names the track, because the row that would have answered "which one?" is the row
         * that just went.
         */
        return back()->with([
            'message' => __('flash.playlist.track_removed', ['name' => $name, 'playlist' => $playlist->name]),
            'type' => 'success',
            'duration' => 3000,
        ]);
    }
}
