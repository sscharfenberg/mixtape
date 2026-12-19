<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Library areas — where the collection lives on disk
    |--------------------------------------------------------------------------
    |
    | One absolute server path per area. The scanner (`php artisan app:update`)
    | walks each of these, and the cleanup step deletes OS/Samba junk from them
    | before anything is analysed. On the live box the media sits under
    | `/var/media`; the per-area env overrides let a dev machine point elsewhere.
    |
    | The keys here line up with App\Enums\TrackType::libraryPathKey(). There are two,
    | and deliberately no third for podcasts: a podcast is something you listen to on the
    | service that publishes it rather than a folder of mp3s anybody downloads.
    |
    | No baked-in defaults on purpose: an area's path is whatever `.env` says, so
    | all three behave the same. Empty OR absent → the area is disabled (app:update
    | skips it, touching no rows). A non-empty path that isn't a directory IS a
    | failure (a typo or a dropped mount) — the scan aborts and alerts rather than
    | risk orphan-deleting the area. `.env.example` ships the live `/var/media`
    | paths as the template; set them per environment.
    |
    */

    'library' => [
        'paths' => [
            'music' => env('MIXTAPE_MUSIC_PATH'),
            'audiobooks' => env('MIXTAPE_AUDIOBOOKS_PATH'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Scan behaviour
    |--------------------------------------------------------------------------
    */

    'scan' => [

        // Audio file extensions the scanner picks up (matched case-insensitively).
        // Only `mp3` is listed; the list lives here rather than in the scanner.
        'extensions' => ['mp3'],

        // Junk files that macOS / Windows / Samba clients scatter through the
        // shares. Deleted (recursively, case-insensitively) BEFORE any analysis
        // so they can't be mistaken for media or dirty a directory listing.
        'cleanup_masks' => [
            'Thumbs.db',    // Windows thumbnail cache
            '._*',          // macOS AppleDouble resource forks
            'AlbumArt*',    // Windows Media Player art cache
            '*.gp5',        // Guitar Pro tab files
            '.DS_Store',    // macOS Finder metadata
            '.@__*',        // Samba / netatalk temp files
            '.smbdelete*',  // Samba deferred-delete temp files
        ],

        // Where a fatal, run-aborting scan error is e-mailed (the command exits
        // non-zero and logs to the `library` channel regardless). Null → log
        // only, no e-mail. Set MIXTAPE_SCAN_ALERT_EMAIL on the live box.
        'alert_email' => env('MIXTAPE_SCAN_ALERT_EMAIL'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Database backups
    |--------------------------------------------------------------------------
    |
    | WHAT THESE PROTECT is the half of the database that is NOT derived from
    | disk: accounts, invites, playlists, listening history, player state,
    | audiobook bookmarks and share links. Everything else — tracks, albums,
    | artists, genres, authors, narrators — is rebuilt from /var/media by
    | `app:update` in well under a minute, so a dump is small and quick.
    |
    | THE PATH BELONGS ON THE BACKUP DRIVE, beside the media's backup. A dump
    | written only to `storage/` lives on the system disk, which is the disk it
    | exists to survive the loss of.
    |
    */

    'backup' => [

        // Where dumps are written: a directory of its own on the backup drive,
        // from where the nightly restic run takes them off-site. The systemd unit
        // names the same mount in RequiresMountsFor=, so an unplugged drive fails
        // the unit rather than quietly filling the root filesystem.
        'path' => env('MIXTAPE_DB_BACKUP_PATH', '/mnt/usb/db-backups'),

        // How many days of dumps to keep. Generous because they are small — the
        // point of a long window is being able to restore to before a mistake
        // that took a while to notice, which is a different failure from a dead
        // disk.
        'retention_days' => (int) env('MIXTAPE_DB_BACKUP_RETENTION_DAYS', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | Audio streaming
    |--------------------------------------------------------------------------
    |
    | How the player's <audio> gets its bytes (SongStreamController).
    |
    | `internal_prefix` NON-EMPTY → the controller answers with an empty body plus
    | an `X-Accel-Redirect` and nginx serves the file from an `internal;` location.
    | That is the only sane arrangement on the live box: streaming a 96 GB
    | collection through php-fpm ties up a worker for the whole length of every
    | song, and there are only so many workers. nginx also handles HTTP Range
    | natively, which is what makes dragging the timeline work.
    |
    | EMPTY or absent (the default, and every dev machine / the test suite) → PHP
    | sends the file itself, with Symfony answering Range requests. There is no nginx
    | to hand off to under `php -S`, and one blocked worker costs nothing locally.
    |
    | Blank and absent MUST behave identically, and the consumer is what guarantees
    | it: a blank `.env` line arrives here as an empty STRING, not null, so
    | SongStreamController guards with `trim((string) …) === ''` — the same rule an
    | unconfigured library area follows above. A `=== null` check here read the
    | shipped blank line as "configured" and 500'd every stream on the dev site.
    |
    | The prefix is a URI, not a path, and each AREA hangs off it under the same key
    | `library.paths` uses — so `/internal-media` expects
    |
    |     location /internal-media/music/ { internal; alias /var/media/music/; }
    |
    | with the alias matching MIXTAPE_MUSIC_PATH. The installable vhost in
    | docs/self-hosting/files/mixtape.prod.nginx.conf ships those locations.
    |
    */

    'stream' => [
        'internal_prefix' => env('MIXTAPE_STREAM_INTERNAL_PREFIX'),
    ],

    /*
    |--------------------------------------------------------------------------
    | The player
    |--------------------------------------------------------------------------
    |
    | `position_heartbeat` — how often, in SECONDS OF PLAYBACK, the browser stores
    | how far into the track it has got (`player_states.queue.positionMs` and the
    | matching localStorage key). It is not a wall clock: the count comes off the
    | audio element's own `timeupdate`, so a paused player writes nothing and a
    | backgrounded tab still counts properly — a timer would be throttled to once a
    | minute there, which is exactly when nobody is watching the tab they left
    | playing.
    |
    | The heartbeat is INSURANCE, not the main mechanism. Every deliberate exit —
    | pausing, changing track, hiding the tab, closing it — writes the position on
    | its own; this only bounds what a crash or a killed browser can lose. So the
    | number trades that loss against requests: at 30 it costs two PUTs a minute per
    | listening device and loses at most half a minute.
    |
    | Raise it on a busy instance, lower it if losing seconds annoys you more than
    | traffic does, and set it to 0 to switch the heartbeat off entirely and rely on
    | the boundaries alone. It is shared with the client through Inertia, so a change
    | takes effect on the next page load (after `config:cache` on a cached box).
    |
    */

    'player' => [
        'position_heartbeat' => (int) env('MIXTAPE_POSITION_HEARTBEAT', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | The instance's calendar
    |--------------------------------------------------------------------------
    |
    | `timezone` — the zone this instance's readers live in, which decides where a
    | DAY and a YEAR begin for the listening history (`/history`, paged over days)
    | and the year in listening (`/history/year`, its months, busiest day and
    | longest run, and which year is "this year"). In `Europe/Berlin` a listen at
    | 00:30 belongs to that morning rather than to the evening before, and New
    | Year's first hour to the new year.
    |
    | It is NOT `app.timezone`, and that one stays UTC: every timestamp is stored
    | and read in `app.timezone`, so changing it would shift every stored time by
    | the offset. Storage never converts; only the bucketing does, in one place
    | (App\Support\InstanceCalendar).
    |
    | A canonical IANA identifier — a Region/City name such as `Europe/Berlin`, or
    | `UTC`, the default. Blank behaves as absent. Never an offset or an abbreviation
    | (`+01:00`, `CET`): a fixed offset is wrong for half the year, and the zone's
    | own rules are what carry its DST changes. Anything else is refused WHERE IT IS
    | USED — the history pages answer 500 with the variable and the bad value in
    | the log, while every other page keeps working (InstanceCalendar argues that
    | against a silent UTC fallback and against a boot-time check). After changing
    | it on a cached box, run `config:cache`.
    |
    */

    'timezone' => env('MIXTAPE_TIMEZONE', 'UTC'),

    /*
    |--------------------------------------------------------------------------
    | Playlists
    |--------------------------------------------------------------------------
    |
    | `export.path_prefix` is what the .m3u export offers as the default prefix in front of
    | every song's stored path, and `export.audiobook_path_prefix` the same in front of every
    | audiobook chapter's. Stored paths are area-relative and carry no root (a track's row says
    | `Radiohead/OK Computer/01 Airbag.mp3`), because the database must not bake in where the
    | collection happens to be mounted — so an exported playlist is only useful once it is
    | told where the FILES will be from the point of view of whatever plays them. Two prefixes
    | because there are two roots: a chapter's path is relative to the audiobooks area, and a
    | device keeps that area somewhere other than its music.
    |
    | Which is not this server. It is the reader's Mac, where the Samba share mounts at
    | /Volumes/media/music and /Volumes/media/audiobooks, or their car's USB stick, where the
    | same music sits at the root. So these are DEFAULTS for text fields the reader edits per
    | export, not settings the app obeys — and deliberately NOT env vars: they describe the
    | machine doing the listening, which the server has no way to know and no business tracking.
    |
    */

    'playlists' => [
        'export' => [
            'path_prefix' => '/Volumes/media/music',
            'audiobook_path_prefix' => '/Volumes/media/audiobooks',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Cover art
    |--------------------------------------------------------------------------
    |
    | Covers are NOT stored in the database (the scanner only records whether a
    | file has one, as `tracks.cover`) — they are extracted on first request and
    | cached as JPEGs. Two sources: the
    | audio file's own embedded picture, and an image sitting beside it in the
    | album directory. A SONG prefers its own embedded picture; an ALBUM prefers
    | the directory image (CoverService::albumPath says why).
    |
    | `width` is the long edge the cached copy is scaled down to — a 1400px
    | booklet scan is a needless megabyte on a detail page. Images smaller than
    | that are cached as-is rather than upscaled.
    |
    */

    'covers' => [

        // Directory images to look for beside the audio file, in this ORDER — the
        // first that matches wins. Matched CASE-INSENSITIVELY, and that is the whole
        // reason this is a list of lower-case names rather than the single exact
        // "Folder.jpg" Windows Media Player is documented to write. Measured against a
        // real collection: of 951 album directories, 923 hold `folder.jpg` in lower case
        // and exactly ONE holds the capitalised spelling — so on a case-sensitive
        // filesystem an exact-name lookup finds art in 1 directory out of 951.
        // It went unnoticed because 12051 of 12060 files carry embedded art, which is
        // checked first for a song and so almost never reaches this list.
        //
        // The order matters where a directory holds several images: 63 of them have
        // `cover.jpg` beside `folder.jpg`, and the collection also contains
        // `back.jpg`, `cd.jpg`, `inlay.jpg` and `booklet.jpg` — a back cover or a
        // disc scan must never become an album's thumbnail by sorting earlier than
        // the front. Names NOT on this list are therefore only ever used when the
        // directory holds exactly one image (see CoverService::directoryImage).
        'folder_images' => [
            'folder.jpg',
            'cover.jpg',
            'front.jpg',
            'folder.png',
            'cover.png',
            'front.png',
        ],

        // Long edge (px) of the cached copy, and its JPEG quality.
        'width' => 450,
        'quality' => 82,
    ],

    /*
    |--------------------------------------------------------------------------
    | Content-Security-Policy
    |--------------------------------------------------------------------------
    |
    | The policy itself is App\Http\Middleware\ContentSecurityPolicy. This only says
    | whether browsers ENFORCE it or merely report what it would have blocked, in the
    | console. Report-only is the default so a changed policy is tried on real traffic
    | before anything can break; the end-to-end suite runs enforced (CSP_ENFORCE in
    | tests/e2e/support/environment.ts) and fails on any violation.
    |
    */

    'csp' => [
        'enforce' => (bool) env('CSP_ENFORCE', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | The workstation's Vite dev server
    |--------------------------------------------------------------------------
    |
    | The dev site only: the URL of the Vite dev server on the developer's own
    | machine (`http://localhost:5173`). A browser that opts in with
    | `?dev-server=on` loads the frontend from there instead of public/build;
    | see App\Http\Middleware\UseLocalDevServer. Unset everywhere else, and
    | production ignores it whatever it says.
    |
    */

    'dev_server' => [
        'url' => env('DEV_SERVER_URL'),
    ],

];
