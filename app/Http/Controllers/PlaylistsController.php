<?php

namespace App\Http\Controllers;

use App\Models\ExportPreset;
use App\Models\Mix;
use App\Models\Playlist;
use App\Services\Mixes\MixTracks;
use App\Services\Playlists\ExportPresetRows;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The Playlists area (`GET /playlists`, route `playlists`, behind auth) — the
 * reader's OWN saved playlists, and the ones somebody else lets them edit
 * (docs/playlists.md → "Editing together"). Single action, so it's invokable.
 *
 * Scoped to the current user at the query, not filtered afterwards: playlists are
 * private per owner (the `(user_id, name)` unique in the migration exists precisely
 * because "your Rock ≠ my Rock"), so a listing that fetched everything and hid the
 * rest would be one forgotten filter away from leaking another account's library. The
 * shared list is read through the collaborator pivot from the reader's side, which can
 * only ever name playlists they were added to.
 *
 * A plain list rather than a DataTable — a person has a handful of playlists, not a
 * thousand, so there is nothing to sort, search or paginate yet. When that changes
 * this becomes a DataTableService call like the Music listings.
 */
class PlaylistsController extends Controller
{
    /**
     * Render the reader's playlists — their own, and the ones they edit with somebody else.
     *
     * The two numbers are AGGREGATES over the entries, computed in this one query: how
     * many tracks (counted through the pivot) and how long they play (summed off the
     * joined tracks). Loading the tracks themselves to count and total them in PHP would
     * read a large part of the library to print two figures per row.
     *
     * TWO LISTS, because only one of them is the reader's to arrange. Their own come in the
     * order they dragged them into (`position`, `name` breaking the tie); the shared ones by
     * name, since their `position` is the OWNER'S arrangement of the owner's lists and means
     * nothing to anybody else. Each row says whose it is (`owner`: null for the reader's own,
     * a username otherwise), which is the badge every entry wears.
     */
    public function __invoke(Request $request): Response
    {
        $user = $request->user();

        $own = $this->rows(Playlist::query()->where('user_id', $user->id))
            ->orderBy('position')
            ->orderBy('name')
            ->get();

        $shared = $this->rows($user->sharedPlaylists()->getQuery())
            ->with('user:id,name')
            ->orderBy('playlists.name')
            ->orderBy('playlists.id')
            ->get();

        return Inertia::render('Playlists/PlaylistsPage', [
            // The export dialog is reachable from here as well as from a playlist's own page
            // (its menu, and the "export all" button), so this page carries what that dialog
            // opens with: the two prefixes a reader with no presets falls back to (songs,
            // audiobook chapters), and their presets themselves.
            'exportPrefix' => (string) config('mixtape.playlists.export.path_prefix'),
            'exportAudiobookPrefix' => (string) config('mixtape.playlists.export.audiobook_path_prefix'),
            'exportPresets' => ExportPresetRows::for(
                ExportPreset::query()->where('user_id', $user->id)->inReadingOrder()->get()
            ),
            // THE PATHS THE WINDOWS-1252 WARNING IS COMPUTED FROM, and the one prop here that is
            // OPTIONAL — Inertia evaluates it only for a partial reload that asks for it by name.
            //
            // The warning has to name the tracks whose paths that encoding cannot carry, which
            // means having the paths; the detail page already holds them for its table, and this
            // page holds nothing but aggregates. Sending them with every visit would put a few
            // hundred strings on a page a reader opens constantly to serve a dialog they open
            // rarely — and computing the answer server-side instead would mean a second
            // implementation of Utils/encoding's table, which is the kind of pair that drifts
            // apart silently. So the listing asks for them at the moment a dialog opens
            // (`router.reload({ only: ["exportPaths"] })`), and the warning appears when they
            // land, which is still before the reader can have chosen Windows-1252.
            'exportPaths' => Inertia::optional(fn (): array => $this->pathsByPlaylist($request)),
            // `ownPlaylists`, NOT `playlists`: a page's props are merged over the shared ones,
            // and `playlists` is the shared offer every "add to playlist" reads (PlaylistOptions,
            // own AND shared). Sent under that name, this list would replace it on exactly this
            // page, and the queue's add dialog here would silently lose the shared playlists.
            'ownPlaylists' => $own->map(fn (Playlist $playlist): array => $this->row($playlist, null))->all(),
            'sharedPlaylists' => $shared->map(fn (Playlist $playlist): array => $this->row($playlist, $playlist->user->name))->all(),
            // The reader's MIXES (docs/mixes.md), the third list on this page — by name, since
            // they are not hand-ordered. Each carries how many songs its rules come to right now:
            // counted, not resolved (MixTracks::count), so the listing never ranks a draw it
            // does not show.
            'mixes' => $user->mixes()
                ->with('user')
                ->orderBy('name')
                ->orderBy('id')
                ->get()
                ->map(fn (Mix $mix): array => [
                    'id' => $mix->id,
                    'name' => $mix->name,
                    'description' => $mix->description,
                    'sort' => $mix->sort->value,
                    'size' => $mix->size,
                    'tracks' => MixTracks::for($mix)->count(),
                ])
                ->all(),
        ]);
    }

    /**
     * The aggregates both lists carry, laid over whichever query picks their rows — one
     * definition, so a playlist reads the same in either list.
     *
     * `playlists.*` named outright because the shared list's query carries the collaborator
     * pivot's join, whose own `id` would otherwise be ambiguous.
     *
     * @param  Builder<Playlist>  $query
     * @return Builder<Playlist>
     */
    private function rows(Builder $query): Builder
    {
        return $query
            ->select('playlists.*')
            ->withCount('playlistTracks as tracks_count')
            // Raw seconds, exactly as a single track's duration goes over — the page
            // clocks it. Null for an empty playlist, which SQL's SUM of no rows gives.
            ->withSum('tracks as duration', 'duration')
            ->withCount('collaborators as collaborators_count');
    }

    /**
     * One entry of either list, every value raw.
     *
     * @return array<string, mixed>
     */
    private function row(Playlist $playlist, ?string $owner): array
    {
        return [
            'id' => $playlist->id,
            'name' => $playlist->name,
            'description' => $playlist->description,
            // Null for the reader's own; the owner's username for one they edit with them.
            'owner' => $owner,
            // How many people besides the owner may edit it — the reader included, on a
            // shared one.
            'collaborators' => (int) $playlist->collaborators_count,
            'tracks' => (int) $playlist->tracks_count,
            'duration' => $playlist->duration === null ? null : (float) $playlist->duration,
            // Raw ISO-8601, formatted on the page against the viewer's locale and
            // timezone — the server cannot know either (Utils/formatting.ts).
            'createdAt' => $playlist->created_at?->toIso8601String(),
            // NULL for a playlist nothing has happened to since, so the page asks one
            // question ("is there an updatedAt?") instead of comparing two timestamps
            // — the same shape `description` uses. Whether a row changed is a fact
            // about the data, which is the server's half; how a date reads is the
            // page's. Both columns are written from one instant on insert, so they are
            // exactly equal until something moves one of them (PlaylistTrack::$touches
            // is what makes adding or removing a track count as a change).
            'updatedAt' => $playlist->updated_at === null || $playlist->updated_at->equalTo($playlist->created_at)
                ? null
                : $playlist->updated_at->toIso8601String(),
        ];
    }

    /**
     * Every track's title and path, grouped by the playlist holding it — what the export
     * dialog's Windows-1252 warning reads. Over every playlist the reader may edit, since a
     * shared one's row offers the same export as their own.
     *
     * ONE QUERY FOR EVERY PLAYLIST rather than one per dialog, because "export all" needs the
     * lot and a per-playlist endpoint would then be a dozen round trips. Grouped here rather
     * than on the client so the caller can hand the dialog exactly the playlists it covers.
     *
     * A query builder rather than the relation: this reads two columns per row and would
     * otherwise hydrate a Track model for each of them. Ordered like the export itself, so the
     * names in a warning appear in the order the file would have listed them.
     *
     * @return array<string, list<array{name: string, path: string}>>
     */
    private function pathsByPlaylist(Request $request): array
    {
        return DB::table('playlist_tracks')
            ->join('tracks', 'tracks.id', '=', 'playlist_tracks.track_id')
            ->whereIn('playlist_tracks.playlist_id', Playlist::query()->editableBy($request->user())->select('playlists.id'))
            ->orderBy('playlist_tracks.position')
            ->orderBy('playlist_tracks.id')
            ->select(['playlist_tracks.playlist_id', 'tracks.name', 'tracks.path'])
            ->get()
            ->groupBy('playlist_id')
            ->map(fn ($rows): array => $rows
                ->map(fn ($row): array => ['name' => $row->name, 'path' => $row->path])
                ->all())
            ->all();
    }
}
