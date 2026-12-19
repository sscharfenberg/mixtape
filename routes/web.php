<?php

use App\Enums\RatingSubject;
use App\Http\Controllers\Audiobooks\AudiobookController;
use App\Http\Controllers\Audiobooks\AudiobookCoverController;
use App\Http\Controllers\Audiobooks\AudiobookDownloadController;
use App\Http\Controllers\Audiobooks\BookmarkController;
use App\Http\Controllers\Audiobooks\ChapterCoverController;
use App\Http\Controllers\Audiobooks\ChapterStreamController;
use App\Http\Controllers\AudiobooksController;
use App\Http\Controllers\Dashboard\DashboardController;
use App\Http\Controllers\Dashboard\ExportPresetController;
use App\Http\Controllers\Dashboard\ExportPresetDefaultController;
use App\Http\Controllers\Dashboard\ExportPresetDeleteController;
use App\Http\Controllers\Dashboard\ExportPresetsController;
use App\Http\Controllers\Dashboard\InvitesController;
use App\Http\Controllers\Dashboard\ScrobblingController;
use App\Http\Controllers\Dashboard\ScrobblingGuideController;
use App\Http\Controllers\Dashboard\SharesController;
use App\Http\Controllers\Dev\AudioProbeController;
use App\Http\Controllers\Dev\IconsController;
use App\Http\Controllers\History\HistoryController;
use App\Http\Controllers\History\ListeningYearController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\Invites\InviteController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\Mixes\MixController;
use App\Http\Controllers\Mixes\MixDeleteController;
use App\Http\Controllers\Mixes\MixExportController;
use App\Http\Controllers\Mixes\MixMetadataController;
use App\Http\Controllers\Mixes\MixShuffleController;
use App\Http\Controllers\Music\AlbumController;
use App\Http\Controllers\Music\AlbumCoverController;
use App\Http\Controllers\Music\AlbumDownloadController;
use App\Http\Controllers\Music\AlbumsController;
use App\Http\Controllers\Music\ArtistController;
use App\Http\Controllers\Music\ArtistsController;
use App\Http\Controllers\Music\GenreController;
use App\Http\Controllers\Music\GenresController;
use App\Http\Controllers\Music\SongController;
use App\Http\Controllers\Music\SongCoverController;
use App\Http\Controllers\Music\SongDownloadController;
use App\Http\Controllers\Music\SongsController;
use App\Http\Controllers\Music\SongStreamController;
use App\Http\Controllers\MusicController;
use App\Http\Controllers\NowPlayingController;
use App\Http\Controllers\Player\PlayController;
use App\Http\Controllers\Player\PlayerStateController;
use App\Http\Controllers\Player\QueueTracksController;
use App\Http\Controllers\Playlists\PlaylistCollaboratorController;
use App\Http\Controllers\Playlists\PlaylistController;
use App\Http\Controllers\Playlists\PlaylistDeleteController;
use App\Http\Controllers\Playlists\PlaylistExportController;
use App\Http\Controllers\Playlists\PlaylistMetadataController;
use App\Http\Controllers\Playlists\PlaylistOrderController;
use App\Http\Controllers\Playlists\PlaylistsExportController;
use App\Http\Controllers\Playlists\PlaylistTrackDeleteController;
use App\Http\Controllers\Playlists\PlaylistTrackOrderController;
use App\Http\Controllers\Playlists\PlaylistTracksController;
use App\Http\Controllers\PlaylistsController;
use App\Http\Controllers\Ratings\RatingController;
use App\Http\Controllers\Scrobbling\ScrobbleTokenController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\Shares\ShareController;
use App\Http\Controllers\Shares\ShareCoverController;
use App\Http\Controllers\Shares\SharePageController;
use App\Http\Controllers\Shares\ShareStreamController;
use App\Http\Controllers\Shares\ShareTrackCoverController;
use Illuminate\Foundation\Http\Middleware\HandlePrecognitiveRequests;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Features;

/******************************************************************************
 * EVERY `throttle:` HERE CARRIES A THIRD ARGUMENT, and it is load-bearing rather
 * than decorative.
 *
 * `throttle:max,decay` keys its bucket on the CALLER ALONE — the authenticated user's
 * id, or the IP for a guest (ThrottleRequests::resolveRequestSignature). The route
 * plays no part in that key. So without a prefix every throttled route in the app
 * shares ONE counter per reader and only the ceiling differs: whichever route has the
 * lowest number is refused first, for traffic that never touched it.
 *
 * That is not hypothetical. It landed the day the album download went in at 10/min: a
 * Playwright spec that only drags playlist rows started failing with a 429 on
 * /playlists/create, because the shared counter was already full. The third argument
 * prefixes the key, so each number below is about the route it sits on.
 *
 * The rule for anything added here: name the bucket after the route. Named limiters
 * (`throttle:login`, `throttle:auth-mail` in web.auth.php) already have keys of their
 * own and need nothing. RateLimitBucketsTest fails the suite if a numeric throttle
 * turns up without a prefix.
 *****************************************************************************/

// Guest landing page.
Route::get('/', HomeController::class)->name('home');

// Language switch — works for guests (session) and authenticated users (DB).
// The frontend posts here via fetch after flipping vue-i18n client-side.
Route::post('/lang/{locale}', [LocaleController::class, 'update'])
    ->middleware('throttle:30,1,locale')
    ->name('locale');

// Authenticated pages. `verified` is folded in only where email verification is switched
// on, so an instance that turns the feature off in config/fortify.php still routes.
Route::middleware(array_filter(['auth', Features::enabled(Features::emailVerification()) ? 'verified' : null]))
    ->group(function () {
        Route::get('/dashboard', DashboardController::class)->name('dashboard');

        // The reader's own share links, and the only place they can be revoked
        // (docs/sharing.md). A dashboard SUBPAGE rather than a section on it: what the
        // dashboard carries is a heading and a link, because a list of unknown length has no
        // business in the middle of a settings page. Both entry points — that section and the
        // header's user menu — are drawn only for a reader who has shared something, off the
        // `shares` shared prop, so an account that has never shared anything never meets the
        // feature at all.
        Route::get('/dashboard/shared', SharesController::class)->name('dashboard.shares');

        // The registration invites this account minted, and where an admin mints another
        // (docs/architecture.md → Access model). A dashboard subpage for the share list's reason;
        // the dashboard draws its way in for an account that can invite or still owns invites — a
        // former admin withdrawing what they sent — and the page refuses anybody else
        // (ShowInvitesRequest, User::mayOpenInvites).
        Route::get('/dashboard/invites', InvitesController::class)->name('dashboard.invites');

        // The devices that scrobble to this account, and where one is connected or revoked
        // (docs/scrobbling.md). A dashboard subpage for the share list's reason, with the setup
        // guide one level below it. Neither prefetches from the dashboard: the first carries a mint
        // dialog (CLAUDE.md → never prefetch a link to a form).
        Route::get('/dashboard/scrobbling', ScrobblingController::class)->name('dashboard.scrobbling');
        Route::get('/dashboard/scrobbling/guide', ScrobblingGuideController::class)->name('dashboard.scrobbling.guide');

        /*
         * THE READER'S .m3u EXPORT PRESETS — a named device ("MacBook", "Auto") holding the
         * three export options, picked in the playlist export modal. A dashboard subpage for
         * the same reason the share list is one: a list of unknown length has no business in
         * the middle of a settings page.
         *
         * `create` is registered ahead of the `{preset}` routes so it keeps matching this one
         * rather than being read as a preset id, and those are UUID-constrained so a stray
         * segment 404s at the router instead of reaching model binding. Ownership lives in the
         * request classes and answers 404, never 403, for somebody else's preset.
         *
         * The two writes carry the FRAMEWORK's HandlePrecognitiveRequests, the right one of the
         * two because these rules live in a FormRequest (Store/UpdateExportPresetRequest): its
         * dispatchers resolve the action's parameters, which is what validates a request class,
         * then abort 204 so the action never runs. Neither kind of validation spends the 30 —
         * App\Http\Middleware\ThrottleRequests counts validate-only traffic in a bucket of its
         * own, so a reader tabbing through the form is not refused their own save.
         */
        Route::get('/dashboard/export-presets', ExportPresetsController::class)
            ->name('dashboard.presets');

        Route::get('/dashboard/export-presets/create', [ExportPresetController::class, 'create'])
            ->name('dashboard.presets.create');

        Route::post('/dashboard/export-presets', [ExportPresetController::class, 'store'])
            ->middleware(['throttle:30,1,preset-create', HandlePrecognitiveRequests::class])
            ->name('dashboard.presets.store');

        Route::get('/dashboard/export-presets/{preset}/edit', [ExportPresetController::class, 'edit'])
            ->whereUuid('preset')
            ->name('dashboard.presets.edit');

        Route::put('/dashboard/export-presets/{preset}', [ExportPresetController::class, 'update'])
            ->whereUuid('preset')
            ->middleware(['throttle:30,1,preset-update', HandlePrecognitiveRequests::class])
            ->name('dashboard.presets.update');

        // Which preset the export modal opens on — one press from the row, rather than a field
        // on the form above (the controller says why). Bounded like the reorder routes rather
        // than like the saves: it is a cheap idempotent press a reader may make a few times
        // while deciding.
        Route::patch('/dashboard/export-presets/{preset}/default', ExportPresetDefaultController::class)
            ->whereUuid('preset')
            ->middleware('throttle:60,1,preset-default')
            ->name('dashboard.presets.default');

        Route::delete('/dashboard/export-presets/{preset}', ExportPresetDeleteController::class)
            ->whereUuid('preset')
            ->middleware('throttle:30,1,preset-delete')
            ->name('dashboard.presets.destroy');

        // What this reader has listened to, by day. NOT a dashboard subpage, unlike the share
        // links above: the dashboard is where an account is administered, and this is about the
        // music — the user menu draws it in a group of its own for the same reason. Its entry
        // there is gated on the `hasPlays` shared prop, so an account that has never finished a
        // track never meets a page that would only tell it so.
        Route::get('/history', HistoryController::class)->name('history');

        // The same listening summed over a calendar year — totals, the months, the top fives
        // (ListeningYearController). The year is optional: without one the page opens on the
        // year a reader means, which is what the history page's link relies on.
        Route::get('/history/year/{year?}', ListeningYearController::class)
            // A listening year of this century or the last: also keeps the range's bounds to dates
            // every engine parses — Postgres has no year 0, so `/history/year/0000` would be a 500.
            ->where('year', '(19|20)[0-9]{2}')
            ->name('history.year');

        // The cross-kind search (docs/search.md) — one engine behind the header overlay and
        // the Music page's field. JSON rather than an Inertia visit, which the controller
        // argues at length: a typeahead that re-rendered the page on every debounce would be
        // the documented way to lose what a reader has typed.
        //
        // Sixty a minute against a 200ms client debounce, in a bucket of its own like every
        // numeric throttle here. It is a READ with nothing to precognise, so the app's
        // validate-only bucket never comes into it: all sixty are real questions.
        Route::get('/search', SearchController::class)
            ->middleware('throttle:60,1,search')
            ->name('search');

        // Top-level browse areas — linked from the header site menu (useSiteAreas). Each is
        // gated in the menu on the library actually holding that kind, never here: a reader
        // who bookmarked one must still get a page rather than a 404.
        Route::get('/music', MusicController::class)->name('music');
        Route::get('/audiobooks', AudiobooksController::class)->name('audiobooks');
        Route::get('/playlists', PlaylistsController::class)->name('playlists');

        // A playlist's METADATA — its name and blurb — created and edited through one
        // controller and one page (PlaylistMetadataController says why).
        //
        // `/playlists/create` is registered ahead of the `{playlist}` routes below so
        // "create" keeps matching it rather than being read as a playlist id, and those
        // are UUID-constrained so a stray segment 404s at the router instead of reaching
        // model binding. Who may edit is the request classes' question (owner or
        // collaborator), answered with a 404 rather than a 403 for anybody else.
        //
        // HandlePrecognitiveRequests — the FRAMEWORK's — drives the form's live validation on
        // both submits, and is the right one of the two because these rules live in a FormRequest
        // (Store/UpdatePlaylistRequest): its dispatchers resolve the action's parameters, which is
        // what validates a request class, and then abort 204 so the action never runs. With the
        // app's HandleControllerPrecognitiveRequest instead, a request merely CLAIMING
        // precognition performs the write — see that class's docblock.
        //
        // Neither kind of validation spends these 30: App\Http\Middleware\ThrottleRequests counts
        // validate-only traffic in a bucket of its own, which is what stops a reader tabbing
        // through the form from being refused their own save.
        Route::get('/playlists/create', [PlaylistMetadataController::class, 'create'])
            ->name('playlists.create');

        Route::post('/playlists', [PlaylistMetadataController::class, 'store'])
            ->middleware(['throttle:30,1,playlist-create', HandlePrecognitiveRequests::class])
            ->name('playlists.store');

        // EVERY playlist as one .zip, with the same three options applied to all of them — the
        // listing's "export all" button. A collection route like the ordering below it, and
        // registered before the `{playlist}` routes for the same reason `create` is: those are
        // UUID-constrained, so "export" cannot be read as a playlist id.
        //
        // Bounded harder than the single export beside it (30/min): this one renders every
        // playlist the reader keeps, so it is the one export worth spending a query per press on
        // rather than per playlist.
        Route::get('/playlists/export', PlaylistsExportController::class)
            ->middleware('throttle:10,1,playlists-export-all')
            ->name('playlists.export.all');

        // The reader's own ordering, written by the listing's drag handles. A collection-level
        // resource because an ordering belongs to the SET, not to any one playlist — and it
        // cannot be mistaken for one: the `{playlist}` routes below are UUID-constrained, so
        // "order" never matches them.
        Route::put('/playlists/order', PlaylistOrderController::class)
            ->middleware('throttle:60,1,playlist-order')
            ->name('playlists.order');

        // One playlist and everything in it — the row-click target of the listing above.
        // Registered after `create` and `order` like the two routes below it, and
        // UUID-constrained for the same reason: those two literal segments must keep
        // matching their own routes rather than being read as a playlist id.
        Route::get('/playlists/{playlist}', PlaylistController::class)
            ->whereUuid('playlist')
            ->name('playlists.show');

        // The playlist as a downloadable .m3u. A GET because the browser does the download
        // itself — see the controller for why that beats a fetch-and-blob — with the format,
        // the encoding and the path prefix as query params on that read.
        Route::get('/playlists/{playlist}/export', PlaylistExportController::class)
            ->whereUuid('playlist')
            ->middleware('throttle:30,1,playlist-export')
            ->name('playlists.export');

        // Tracks INTO one playlist — what a detail page's "add to playlist" block writes, and
        // what the play queue's menu writes for everything it holds. A POST because every call
        // appends rows; a double submit is made harmless by the service skipping what the
        // playlist already has, not by the verb. The body names its tracks either as a subject
        // ("this artist") or as a list of ids (the queue) — see the request.
        //
        // Throttled on the same bound as the export beside it: this is a deliberate press, not
        // something a player fires per track.
        Route::post('/playlists/{playlist}/tracks', PlaylistTracksController::class)
            ->whereUuid('playlist')
            ->middleware('throttle:30,1,playlist-tracks')
            ->name('playlists.tracks.store');

        // The running order INSIDE one playlist, written by the detail page's drag handles.
        // Nested under the playlist because its entries belong to it and to nothing else —
        // the collection-level `/playlists/order` above orders the playlists themselves.
        Route::put('/playlists/{playlist}/tracks/order', PlaylistTrackOrderController::class)
            ->whereUuid('playlist')
            ->middleware('throttle:60,1,playlist-track-order')
            ->name('playlists.tracks.order');

        // WHO ELSE MAY EDIT IT (docs/playlists.md → "Editing together"): add a person by
        // username, or take one off — which is also how a collaborator leaves. Both pressed on
        // the edit page, and both deliberate single presses, so a tight ceiling of their own.
        // The `{collaborator}` is a User bound by id; the request checks they are on THIS
        // playlist before anything else.
        Route::post('/playlists/{playlist}/collaborators', [PlaylistCollaboratorController::class, 'store'])
            ->whereUuid('playlist')
            ->middleware('throttle:20,1,playlist-collaborator-add')
            ->name('playlists.collaborators.store');

        Route::delete('/playlists/{playlist}/collaborators/{collaborator}', [PlaylistCollaboratorController::class, 'destroy'])
            ->whereUuid(['playlist', 'collaborator'])
            ->middleware('throttle:30,1,playlist-collaborator-remove')
            ->name('playlists.collaborators.destroy');

        Route::get('/playlists/{playlist}/edit', [PlaylistMetadataController::class, 'edit'])
            ->whereUuid('playlist')
            ->name('playlists.edit');

        Route::put('/playlists/{playlist}', [PlaylistMetadataController::class, 'update'])
            ->whereUuid('playlist')
            ->middleware(['throttle:30,1,playlist-update', HandlePrecognitiveRequests::class])
            ->name('playlists.update');

        // One entry out of one playlist, pressed straight from its row. The ENTRY id, not the
        // track's: the same track may sit in a playlist twice, so a track id would not say
        // which of the two to remove (DeletePlaylistTrackRequest carries the whole argument).
        //
        // Registered ahead of the playlist DELETE below only for readability — the two cannot
        // be confused, since this one has two more segments.
        //
        // A LOOSER BOUND THAN THE WRITES ABOVE, at the reorder's 60 rather than the update's
        // 30: tidying a playlist is a burst — a reader prunes six entries in the time it takes
        // to read them — where a rename is one considered save. Its own bucket per the rule at
        // the top of this file.
        Route::delete('/playlists/{playlist}/tracks/{entry}', PlaylistTrackDeleteController::class)
            ->whereUuid(['playlist', 'entry'])
            ->middleware('throttle:60,1,playlist-track-delete')
            ->name('playlists.tracks.destroy');

        // The playlist itself, behind a confirmation dialog on its detail page. The database
        // cascades from here into `playlist_tracks` AND `shares`, so this also revokes every
        // link minted from the playlist — see DeletePlaylistRequest.
        //
        // 10/min, the tightest write here, and deliberately: this is the one act on a playlist
        // that cannot be undone by doing the opposite, so there is no reader-facing reason to
        // want it in a burst.
        Route::delete('/playlists/{playlist}', PlaylistDeleteController::class)
            ->whereUuid('playlist')
            ->middleware('throttle:10,1,playlist-delete')
            ->name('playlists.destroy');

        // MIXES (docs/mixes.md): playlists that fill themselves from a saved rule set. Listed on
        // the playlists page, owned by one account, and refused with a 404 to anybody else
        // (AuthorizesMixOwnership). `/mixes/create` is registered ahead of the UUID-constrained
        // `{mix}` routes, though the constraint alone already keeps it from being read as an id.
        //
        // The form's two writes carry HandlePrecognitiveRequests for the name's live `unique`
        // check, as the playlist form's do. A save lands on the mix, not the listing.
        Route::get('/mixes/create', [MixMetadataController::class, 'create'])
            ->name('mixes.create');

        Route::post('/mixes', [MixMetadataController::class, 'store'])
            ->middleware(['throttle:30,1,mix-create', HandlePrecognitiveRequests::class])
            ->name('mixes.store');

        Route::get('/mixes/{mix}', MixController::class)
            ->whereUuid('mix')
            ->name('mixes.show');

        Route::get('/mixes/{mix}/edit', [MixMetadataController::class, 'edit'])
            ->whereUuid('mix')
            ->name('mixes.edit');

        Route::put('/mixes/{mix}', [MixMetadataController::class, 'update'])
            ->whereUuid('mix')
            ->middleware(['throttle:30,1,mix-update', HandlePrecognitiveRequests::class])
            ->name('mixes.update');

        // A new random draw — a write, because the seed is what the page, the export and a
        // guest's link all read (MixShuffleController).
        Route::post('/mixes/{mix}/shuffle', MixShuffleController::class)
            ->whereUuid('mix')
            ->middleware('throttle:30,1,mix-shuffle')
            ->name('mixes.shuffle');

        // The songs it holds right now, as an .m3u — the playlist export's options and writer.
        Route::get('/mixes/{mix}/export', MixExportController::class)
            ->whereUuid('mix')
            ->middleware('throttle:30,1,mix-export')
            ->name('mixes.export');

        // Behind a confirmation, because it revokes every link to the mix (`shares.mix_id`
        // cascades) — the same tight ceiling the playlist delete keeps, for the same reason.
        Route::delete('/mixes/{mix}', MixDeleteController::class)
            ->whereUuid('mix')
            ->middleware('throttle:10,1,mix-delete')
            ->name('mixes.destroy');

        // What is playing right now. Offered by the header only while the queue holds
        // something (useSiteAreas), but reachable regardless: the queue is client state,
        // so the server cannot know whether this page has anything to show — and a URL
        // that 404s depending on a browser's localStorage would be a worse answer than a
        // page that says the queue is empty.
        Route::get('/now-playing', NowPlayingController::class)->name('now-playing');

        // Music sub-sections — the "see all" targets from the browse widgets. All four
        // are real server-driven listings.
        Route::get('/music/albums', AlbumsController::class)->name('music.albums');
        Route::get('/music/artists', ArtistsController::class)->name('music.artists');
        Route::get('/music/genres', GenresController::class)->name('music.genres');
        Route::get('/music/songs', SongsController::class)->name('music.songs');

        // One album's detail page — the row-click target of the Albums listing —
        // and its cover art. Same shape and the same two reasons as the song pair
        // below: registered after `/music/albums` so the listing keeps matching,
        // and UUID-constrained so a stray segment 404s at the router.
        Route::get('/music/albums/{album}', AlbumController::class)
            ->whereUuid('album')
            ->name('music.albums.show');

        Route::get('/music/albums/{album}/cover', AlbumCoverController::class)
            ->whereUuid('album')
            ->name('music.albums.cover');

        // The whole album as a .zip — its tracks and the non-audio files beside them on
        // the share. A GET because the browser does the download itself, the same
        // reasoning the playlist export carries; the archive is streamed rather than
        // built on disk first (App\Services\Media\ZipStream says why, with numbers).
        //
        // Throttled well below the song route: this is a deliberate press that can cost a
        // gigabyte, not something a page fires while being read. The lowest ceiling in the
        // app, which is exactly why it needs its own bucket — see the note at the top of
        // this file, where this route is the one that found the problem.
        Route::get('/music/albums/{album}/download', AlbumDownloadController::class)
            ->whereUuid('album')
            ->middleware('throttle:10,1,album-download')
            ->name('music.albums.download');

        // One artist's detail page — the row-click target of the Artists listing, and
        // where the artist tile on a song or album page leads. Same two reasons for the
        // shape as the pairs above: registered after `/music/artists` so the listing
        // keeps matching, UUID-constrained so a stray segment 404s at the router. No
        // cover route beside it — MixTape stores no artist images.
        Route::get('/music/artists/{artist}', ArtistController::class)
            ->whereUuid('artist')
            ->name('music.artists.show');

        // One genre's detail page — the row-click target of the Genres listing, and where
        // the genre tile on an artist's page leads. Same shape and the same two reasons as
        // its siblings: after the listing so that keeps matching, UUID-constrained so a
        // stray segment 404s at the router.
        Route::get('/music/genres/{genre}', GenreController::class)
            ->whereUuid('genre')
            ->name('music.genres.show');

        // One song's detail page — the row-click target of the Songs listing.
        // Registered after the listing so `/music/songs` keeps matching it, and
        // constrained to a UUID so a stray path segment 404s here instead of
        // reaching the controller's model binding.
        Route::get('/music/songs/{song}', SongController::class)
            ->whereUuid('song')
            ->name('music.songs.show');

        // The song's cover art, extracted from the file on first request. A route
        // rather than a URL under /storage: covers live behind the same auth as
        // the page that shows them (and `public/storage` points at the *server's*
        // storage dir, which doesn't exist on a dev machine).
        Route::get('/music/songs/{song}/cover', SongCoverController::class)
            ->whereUuid('song')
            ->name('music.songs.cover');

        // The audio itself — the <audio src> the player loads. Same shape and the
        // same reasons as the cover route beside it: behind auth, UUID-constrained,
        // and a separate controller because it answers with bytes rather than a page.
        Route::get('/music/songs/{song}/stream', SongStreamController::class)
            ->whereUuid('song')
            ->name('music.songs.stream');

        // The same bytes as an attachment — the file to KEEP rather than to play. Its own
        // route rather than a query param on the stream, so the two cannot be confused by
        // a cache or by a <audio> element following a redirect. Same gate as the page:
        // whoever may look at a song may download it.
        Route::get('/music/songs/{song}/download', SongDownloadController::class)
            ->whereUuid('song')
            ->middleware('throttle:30,1,song-download')
            ->name('music.songs.download');

        /*
         * ---------------------------------------------------------------------
         * Audiobook media — the same five shapes as music, one area over.
         *
         * THE CHAPTER ROUTES ARE FLAT rather than nested under their book, mirroring
         * `/music/songs/{song}/…` exactly: everything here is behind `auth` and any reader
         * may play any chapter, so nesting would buy no authorization — only a longer URL
         * and a trap for a chapter whose file carries no album tag, which then has no book
         * to be nested under. AuthorizesAudiobookChapter records the same reasoning.
         *
         * Registered AFTER `/audiobooks` and before nothing, so the literal `chapters`
         * segment cannot be read as a book's UUID; every id is `whereUuid`-constrained, so
         * a stray segment 404s at the router rather than at model binding.
         */
        // One book's page — the row-click target of the books listing, and where a queued
        // chapter points. Registered before the chapter routes below only for readability;
        // they cannot collide, since `chapters` is not a UUID.
        Route::get('/audiobooks/{audiobook}', AudiobookController::class)
            ->whereUuid('audiobook')
            ->name('audiobooks.show');

        // Where the reader has got to in this book. A PUT because it is idempotent — one row
        // per (reader, book), written over and over as a chapter plays — and throttled
        // generously because the browser beats a heartbeat here: config
        // `mixtape.player.position_heartbeat` is 30 SECONDS OF PLAYBACK, so a reader with
        // three books open cannot approach this in an honest hour.
        Route::put('/audiobooks/{audiobook}/bookmark', BookmarkController::class)
            ->whereUuid('audiobook')
            ->middleware('throttle:120,1,audiobook-bookmark')
            ->name('audiobooks.bookmark');

        Route::get('/audiobooks/chapters/{chapter}/stream', ChapterStreamController::class)
            ->whereUuid('chapter')
            ->name('audiobooks.chapters.stream');

        Route::get('/audiobooks/chapters/{chapter}/cover', ChapterCoverController::class)
            ->whereUuid('chapter')
            ->name('audiobooks.chapters.cover');

        Route::get('/audiobooks/{audiobook}/cover', AudiobookCoverController::class)
            ->whereUuid('audiobook')
            ->name('audiobooks.cover');

        // The whole book as a .zip. The ceiling matches the album's for the reason that one
        // records — it is the most expensive thing a reader can ask for — and it is the
        // route that discovered throttles share a bucket, hence the third argument.
        Route::get('/audiobooks/{audiobook}/download', AudiobookDownloadController::class)
            ->whereUuid('audiobook')
            ->middleware('throttle:10,1,audiobook-download')
            ->name('audiobooks.download');

        // Mint a link that lets someone WITHOUT an account listen to one subject
        // (docs/sharing.md) — pressed by the "share" button in a song / album / artist
        // hero. Answers JSON rather than a redirect, because the caller wants a string to
        // show, not a page; see the controller.
        //
        // A POST even though it is idempotent in practice (the reader's own live link for a
        // subject is handed back rather than duplicated): the FIRST press creates a row, and
        // a verb chosen from what usually happens would be lying about what can happen.
        //
        // A LOW CEILING ON PURPOSE. This is a deliberate press — one per thing a reader
        // decides to send — and it is the only route in the app that mints a capability
        // reachable without a session, so the bucket bounds how fast a compromised account
        // can manufacture them. Its own bucket, per the note at the top of this file.
        Route::post('/shares', [ShareController::class, 'store'])
            ->middleware('throttle:20,1,share-create')
            ->name('shares.store');

        // Revoke one — which is to say DELETE the row, the row being the capability. Every
        // route under `/s/{share}` binds it, so this one statement makes the page, both cover
        // routes and the stream 404 at the router, for the holder and for anybody they
        // forwarded it to. Only the minter may press it, and a stranger's id answers 404
        // rather than 403 (DestroyShareRequest).
        //
        // A HIGHER CEILING THAN MINTING, which looks backwards and is not: minting manufactures
        // capabilities and is worth rationing, while revoking only ever destroys them — the
        // dangerous direction is a reader who cannot tidy up fast enough. Its own bucket, per
        // the note at the top of this file.
        Route::delete('/shares/{share}', [ShareController::class, 'destroy'])
            ->whereUuid('share')
            ->middleware('throttle:30,1,share-revoke')
            ->name('shares.destroy');

        // Re-activate an EXPIRED one for another seven days — the same URL, working again,
        // which is what makes the thirty-day grace period worth having.
        // A PATCH because it changes one field of a row that goes on being the same row, and
        // the same request twice leaves the same state (bar the clock). Only the minter may,
        // and only while the link is actually dead: renewing a LIVE one would be the extension
        // the mint route's re-hand rule exists to prevent, so RenewShareRequest refuses it —
        // both refusals answering 404, which it explains.
        //
        // MINTING'S CEILING RATHER THAN REVOKING'S, because this manufactures a working link:
        // it is the same act as minting from the reader's side, on a row that already exists.
        // Its own bucket, per the note at the top of this file.
        Route::patch('/shares/{share}/renew', [ShareController::class, 'renew'])
            ->whereUuid('share')
            ->middleware('throttle:20,1,share-renew')
            ->name('shares.renew');

        // Mint a registration invite from the browser — the dashboard's counterpart to
        // `php artisan app:invite`, for an admin. Answers JSON rather than a redirect, because the
        // link carries the only copy of the plaintext code and must not travel through the session
        // (the controller says why).
        //
        // THE LOWEST CEILING IN THE APP NEXT TO DOWNLOADS. This is the one route that manufactures
        // ACCOUNTS: an admin onboards a relative now and then, and the bucket bounds what a stolen
        // admin session could hand out. Its own bucket, per the note at the top of this file.
        Route::post('/invites', [InviteController::class, 'store'])
            ->middleware('throttle:10,1,invite-create')
            ->name('invites.store');

        // Withdraw one — delete the row, after which its link registers nobody. Only the account
        // that minted it may, and anybody else's id answers 404 (DestroyInviteRequest). A higher
        // ceiling than minting for the reason revoking a share has one: it only ever destroys.
        Route::delete('/invites/{invite}', [InviteController::class, 'destroy'])
            ->whereUuid('invite')
            ->middleware('throttle:30,1,invite-revoke')
            ->name('invites.destroy');

        // Connect a device to the scrobble endpoint — answers JSON carrying the token, which is
        // shown once and stored only as a hash, so it must not travel through the session (the
        // invite's reasoning, ScrobbleTokenController). Ten a minute: a reader connects a phone
        // now and then, and the ceiling bounds what a stolen session could leave behind.
        Route::post('/scrobble-tokens', [ScrobbleTokenController::class, 'store'])
            ->middleware('throttle:10,1,scrobble-token-create')
            ->name('scrobble-tokens.store');

        // Revoke one — the device's next submission is refused. Only its owner may, and anybody
        // else's id answers 404 (DestroyScrobbleTokenRequest).
        Route::delete('/scrobble-tokens/{scrobbleToken}', [ScrobbleTokenController::class, 'destroy'])
            ->whereUuid('scrobbleToken')
            ->middleware('throttle:30,1,scrobble-token-revoke')
            ->name('scrobble-tokens.destroy');

        // Give a song, an album or an audiobook stars, or take them back. JSON both ways: a
        // press changes three numbers on a page, and an Inertia visit would re-render the whole
        // detail page to deliver them (RatingController). `{subject}` is narrowed to the kinds
        // App\Enums\RatingSubject knows, so a genre or a chapter is a 404 at the router, and the
        // request classes check that the id names a row of that kind.
        //
        // A PUT because the same stars twice leave the same row, and a DELETE because clearing is
        // removing the row. The client writes only the value the stars come to rest on, so 60 a
        // minute is far above a reader rating as they listen. Each verb its own bucket, per the
        // note at the top of this file.
        Route::put('/ratings/{subject}/{id}', [RatingController::class, 'update'])
            ->whereIn('subject', array_column(RatingSubject::cases(), 'value'))
            ->whereUuid('id')
            ->middleware('throttle:60,1,rating-update')
            ->name('ratings.update');

        Route::delete('/ratings/{subject}/{id}', [RatingController::class, 'destroy'])
            ->whereIn('subject', array_column(RatingSubject::cases(), 'value'))
            ->whereUuid('id')
            ->middleware('throttle:60,1,rating-clear')
            ->name('ratings.destroy');

        // The play queue, synced up from the browser. A PUT rather than a POST because it
        // REPLACES one row that is read and written wholesale — the same request twice
        // leaves the same state, which matters when the last one is fired by a tab that is
        // closing. It answers 204 and is deliberately not an Inertia visit; the read half
        // travels the other way, as a shared prop on a full page load
        // (HandleInertiaRequests). Throttled because it fires on every track change: a
        // stuck client cannot hammer the database, and 60/minute is far above one write
        // per song.
        Route::put('/player/state', PlayerStateController::class)
            ->middleware('throttle:60,1,player-state')
            ->name('player.state.update');

        // One listen, written when the browser has heard enough of a track to call it
        // played. A POST because every one of them is a new row — this is an event log, not
        // a counter — and throttled on the same generous bound as the queue above: a
        // listener at 3× on a short track can legitimately produce a play a few seconds
        // apart, and 60 a minute is far beyond that while still bounding a stuck client.
        Route::post('/player/plays', PlayController::class)
            ->middleware('throttle:60,1,player-plays')
            ->name('player.plays.store');

        // What a listing's ticked checkboxes mean, in queue entries. A POST for a READ, which
        // the controller defends: a hundred UUIDs is a query string no reader should have in
        // their history. It stands in for the `queueTracks` prop the detail pages fetch by
        // partial reload — a listing has no subject to hang that prop on.
        //
        // Twenty a minute in a bucket of its own. This fires on a button press rather than on
        // a keystroke, so it needs nothing like search's sixty, and one selection resolved per
        // three seconds is already far past pressing play on purpose.
        Route::post('/queue/tracks', QueueTracksController::class)
            ->middleware('throttle:20,1,queue-tracks')
            ->name('queue.tracks');
    });

/******************************************************************************
 * SHARE LINKS — `/s/{share}`, the one part of this app a person WITHOUT AN ACCOUNT
 * may reach the library through (docs/sharing.md).
 *
 * A SPACE OF ITS OWN, rather than teaching the routes above to accept "authenticated
 * OR entitled". Every sub-route resolves its subject THROUGH the share row, so
 * containment is structural: a share of one album cannot address a track outside it,
 * because the route has no way to name one. The alternative reuses more code and turns
 * the auth boundary from a line you read into logic you reason about, on a box that is
 * deliberately reachable from the internet. With the split, the group above goes on
 * saying that everything under /music sits behind `auth`, full stop.
 *
 * EVERY ONE OF THEM IS RATE-LIMITED, and unlike the routes above these key on IP alone
 * — a guest has no user id. This is the app's only unauthenticated surface that reaches
 * the disk, which makes it the most abuse-exposed thing on the box; the ceilings are set
 * by what one household's listening actually costs, not by what feels tidy.
 *
 * The `{share}` id IS the capability (a UUIDv7 — 62 random bits), so there is
 * nothing else to present. All four are UUID-constrained, so a stray segment 404s at the
 * router rather than reaching model binding.
 *****************************************************************************/
Route::prefix('s')->name('shares.')->group(function () {
    // The guest page. An EXPIRED link still renders — it says so, and names the thing, so
    // the reader can ask for a new one; a REVOKED one 404s here at binding, because
    // revoking deletes the row. See SharePageController for why that difference is right.
    //
    // 60 a minute is a page a reader opens once and then sits on; it is high enough that a
    // family behind one NAT cannot refuse each other by opening links.
    Route::get('/{share}', SharePageController::class)
        ->whereUuid('share')
        ->middleware('throttle:60,1,share-page')
        ->name('show');

    // The subject's own artwork — the hero image. Registered before `/{share}/tracks/…`
    // for readability only; "cover" cannot be mistaken for anything, since the segment
    // after a share id is a literal in both cases.
    Route::get('/{share}/cover', ShareCoverController::class)
        ->whereUuid('share')
        ->middleware('throttle:60,1,share-cover')
        ->name('cover');

    // One granted track's audio. THE CEILING HAS TO SURVIVE ORDINARY LISTENING: a Range
    // request re-enters this route, so a listener dragging the timeline spends several per
    // track, and an album played through spends one per song on top. 120 a minute is far
    // above both while still bounding a script that has guessed nothing but is pulling what
    // it was given.
    Route::get('/{share}/tracks/{track}/stream', ShareStreamController::class)
        ->whereUuid('share')
        ->whereUuid('track')
        ->middleware('throttle:120,1,share-stream')
        ->name('tracks.stream');

    // One granted track's cover — the thumbnail beside a row, and in the queue panel.
    // THE HIGHEST CEILING IN THE APP, because this is the one route a single page load can
    // fire dozens of: an artist share lists every track it grants, one thumbnail each. The
    // images are lazy-loaded (CoverImage), so a long list only pays for what is scrolled
    // into view, but a reader who scrolls a 200-track artist share should not find the
    // artwork stops loading half way down.
    Route::get('/{share}/tracks/{track}/cover', ShareTrackCoverController::class)
        ->whereUuid('share')
        ->whereUuid('track')
        ->middleware('throttle:240,1,share-track-cover')
        ->name('tracks.cover');
});

// Authentication (login / logout). Kept in a dedicated file as the auth surface
// grows (password reset, two-factor, …); see the note in web.auth.php.
require __DIR__.'/web.auth.php';

// Dev pages — not linked from anywhere. Registered only outside production so
// the public instance never exposes them (this app is internet-facing).
if (! app()->isProduction()) {
    Route::get('/icons', IconsController::class)->name('dev.icons');

    // Does audio survive the screen going off once the element is routed through an
    // AudioContext? A throwaway measurement standing in front of the Now Playing page's EQ
    // visualiser — see the controller. Behind `auth` unlike the gallery beside it, because
    // what it plays is: the stream route is authenticated, so a page rendered for a guest
    // would offer a player that could only redirect to the login form.
    Route::get('/dev/audio-probe', AudioProbeController::class)
        ->middleware('auth')
        ->name('dev.audio-probe');
}
