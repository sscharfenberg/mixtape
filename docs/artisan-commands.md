# Artisan commands

Project-specific `artisan` commands for MixTape (namespaced `app:*`). Framework
and package commands (`migrate`, `queue:work`, …) are not listed here — run
`php artisan list` for the full set.

> Run everything from the app root. On a server, artisan resolves its base path
> from its own location, so an absolute path works from any working directory.

## Index

| Command | Summary |
| --- | --- |
| [`app:invite`](#appinvite) | Mint a one-time, expiring registration invite link |
| [`app:role`](#approle) | Make an account an admin (may mint invites) or a user |
| [`app:update`](#appupdate) | Scan the media library into the database (cleanup + content-hash diff) |
| [`app:clean`](#appclean) | Delete OS/Samba junk files from the library shares (the cleanup step, standalone) |
| [`app:audit`](#appaudit) | Report everything that can be wrong with the library — tags, structure, scan drift |
| [`app:replaygain`](#appreplaygain) | Write ReplayGain tags into the library's files with rsgain (weekly; first run by hand) |
| [`app:playlist`](#appplaylist) | Fill a playlist with random tracks from the scanned library |
| [`app:db-backup`](#appdb-backup) | Dump the database to the backup drive, verify it, prune old dumps |
| [`app:db-restore`](#appdb-restore) | Restore the database from one of those dumps (interactive, destructive) |

---

## `app:invite`

Mints a **one-time, expiring registration invite** and prints a link to share.

```
php artisan app:invite {note?} {--days=7}
```

### Why it exists

MixTape onboarding is **invite-only**: open self-service registration is disabled
by design. The `registration` feature is enabled in `config/fortify.php`, but
every registration path demands a valid invite — there is no way to create an
account without one. This is the headline access model: the owner shares music
with family and friends, and each new account must be deliberately granted.
`app:invite` is the operator's way to grant one at the shell — it creates the
invite row and hands back the URL to send to the person being onboarded. An
account with the `admin` role mints the same invites from its dashboard
(`/dashboard/invites`); an invite made here belongs to no account, so it appears
on nobody's dashboard and is withdrawn only by deleting the row.

### What it does

1. Generates a high-entropy, URL-safe code (`Str::random(40)`).
2. Stores **only the SHA-256 hash** of that code in the `invites` table
   (`token`), together with an optional `note` and a `valid_until` timestamp set
   to `now + --days`.
3. Prints the registration link: `…/register?code=<plaintext>`.

The recipient opens the link, which reaches the registration page **only if the
code is still valid** (unknown / expired / already-used codes bounce to the login
page with an error toast). They choose a username + e-mail + password, and on
success the invite row is **deleted** — the link can never be used again.

### Arguments & options

| Name | Kind | Default | Meaning |
| --- | --- | --- | --- |
| `note` | argument (optional) | *prompted* | Free-text reminder of who the invite is for. The invite is **not** tied to the account it will create, so this note is the only human hint of the intended recipient. If omitted on the command line, the command **asks** for it interactively; press enter to leave it blank. |
| `--days` | option | `7` | How many days the invite stays valid. Must be ≥ 1. |

### Examples

```bash
# Interactive: prompts for the note, valid for 7 days
php artisan app:invite

# Note supplied inline, custom expiry
php artisan app:invite "Oma" --days=14
```

Example output:

```
 Invite minted — valid for 14 days.
   Note: Oma

 Registration link (copy & share — shown only once):
   https://example.tld/register?code=Xq3…40chars…
```

> The absolute URL is built from `APP_URL`, so make sure that is set correctly on
> the box you run the command from (otherwise the printed host is wrong).

### Security model & notes

- **The plaintext code is never stored.** Only its SHA-256 hash lives in the DB,
  so a database dump reveals no usable invites. SHA-256 (not bcrypt) is the right
  choice because the code is already high-entropy random, and a plain digest can
  be looked up by an indexed equality query.
- **Single-use.** The invite row is deleted the moment it is redeemed
  (`App\Actions\Fortify\CreateNewUser`), inside the same DB transaction (with a
  row lock) that creates the user — so two people racing the same link cannot
  both register, and a leaked link is good for at most one account.
- **Shown once.** Because only the hash is stored, a lost link cannot be
  recovered — mint a new invite instead. (This mirrors how password-reset tokens
  behave.)
- **Expiry is enforced on use**, not by a background job. Expired-but-unredeemed
  rows simply stop working; prune them later if desired.

### Related code

- `app/Console/Commands/CreateInvite.php` — the command.
- `app/Models/Invite.php` — the model (`hashCode()`, casts).
- `database/migrations/*_create_invites_table.php` — the schema.
- `app/Rules/ValidInvite.php` + `app/Actions/Fortify/CreateNewUser.php` — the
  redemption path (validate → lock → create user → delete invite).
- `routes/web.auth.php`, `app/Http/Controllers/Auth/AuthController.php` — the
  `GET` / `POST /register` wiring.
- `resources/app/pages/Auth/RegisterPage.vue` — the registration form.

---

## `app:role`

Gives an account a role: **`admin`** may mint registration invites from the
dashboard, **`user`** may not. Nothing else differs between the two.

```
php artisan app:role {name} {role}
```

### Why it exists

Minting invites creates accounts, so the right to do it is granted at the shell,
by whoever can already run artisan on the box — never by a web request. Every
account is a `user` until this says otherwise, the operator's included: nothing
in the database says which account belongs to the person running the box, so the
operator promotes themselves once.

### Arguments

| Name | Meaning |
| --- | --- |
| `name` | The account's **login name** (`users.name`), matched case-insensitively on Postgres. |
| `role` | `admin` or `user` (case-insensitive). |

An unknown role or account exits non-zero and changes nothing. Setting the role
an account already has succeeds and says so.

Making an admin a `user` again stops them minting, and does **not** withdraw what
they already sent: their live invites keep working until they expire. The command
says how many are left, and the account keeps its invites section on the
dashboard — without the mint button — so it can withdraw them itself.

### Examples

```bash
php artisan app:role <your-login-name> admin   # may mint invites from /dashboard/invites
php artisan app:role <login-name> user          # a listener again (see below)
```

---

## `app:update`

Scans the media library on disk into the database.

```
php artisan app:update {--area=*} {--skip-cleanup} {--reread} {--allow-mass-delete}
```

### Why it exists

The library is the mp3/audiobook collection on disk; the database is a queryable
index of it. `app:update` reconciles the two. It runs on the host (cron / manual)
whenever files are added, removed, re-tagged, or moved.

### What it does

1. **Cleanup** (unless `--skip-cleanup`) — deletes OS/Samba junk (`.DS_Store`,
   AppleDouble `._*`, `Thumbs.db`, Samba `.@__*` / `.smbdelete*`, …) from the
   library roots *before* anything is analysed, so it can't be mistaken for media.
   Masks: `config('mixtape.scan.cleanup_masks')`.
2. **Scan** — a **content-hash diff**, not a truncate-and-rebuild
   ([`data-model.md`](data-model.md) → *The one fact that colours everything*).
   Per area, in one transaction: unchanged files fast-path on
   `(path, size, mtime)`; a same-path byte change is a re-tag (update in place); a
   new path is hash-matched against vanished rows to catch renames; the rest are
   inserts; gone files are relink-then-cascade deleted (unless the mass-delete guard below
   keeps them); orphan taxonomy/collections are pruned.
3. **Reconcile each container** — an album's or book's cover image, and its **year**. Both are
   facts about a CONTAINER derived from its files, so neither can be written by a single track:
   the year moves only when **every file of the container agrees** on one, which is what stops a
   single mis-tagged file re-dating a record and makes the outcome independent of the order the
   walk read them in (`LibraryScanService::syncCollectionYears`). An existing container whose
   files disagree keeps its year, and a new one gets none (a file with no year disagrees with a
   dated one) — guessing a winner would invent a fact about a release out of a tagging mistake.
   Unanimity is measured over the WHOLE container, so correcting one file of a fifteen-track
   album makes the scan read the other fourteen before it decides.

**Identity is the audio-frame hash**, so a rename *or* a re-tag keeps the track's
id — playlists, most-played, and share links stay anchored. Two files with
identical audio are two rows (clones) sharing a hash.

**Re-casing an artist, genre or album title renames the row in place** (`NARGAROTH` →
`Nargaroth`), id intact — so the URLs to it, and any share pointing at it, keep working. It
needs explicit handling: name dedup is a case-insensitive column collation, so a plain
`firstOrCreate` *finds* the old row and hands it back unchanged, with no insert and no update
to notice. The tags are the source of truth for the spelling, so the scan adopts it
(`LibraryScanService::adoptSpelling`). **Any other rename mints a new row** and the old one is
pruned, so a URL naming the old artist or album stops working; the share links sent for it,
and the mix rules naming an artist or genre, move to the new row when its tracks all went to
one ([`sharing.md`](sharing.md) → *A re-tag is not a drop*).

> **A scan only re-reads files whose `(size, mtime)` moved**, so this fixes future re-tags and
> does not retroactively repair a name that a previous scan already recorded. If a row is
> stuck on an old spelling, `touch` the files (or re-save the tags) and scan again.
>
> **`--reread` is the exception**: it drops the fast path entirely, so every file's tags are read
> again and everything derived from them is rebuilt — a stale spelling, a value that had nowhere to
> be written, a column added after the files were last read (NULL until then). Three real cases
> need it and none is visible to an ordinary scan:
>
> 1. **a tagger that preserves mtimes** — and ID3v2 padding is designed to absorb a tag edit without
>    moving the size either, so such an edit is invisible in both fields the fast path compares;
> 2. **a value read but not stored** — as a file's year was before `tracks.year` existed;
> 3. **a new column** — NULL on every existing row until its file is read again.
>
> It costs a full read of the library, because the content hash is taken over the audio stream: to
> read a file's tags is to read the file. A routine scan of 12,000 files takes under a second. That
> is why it is a flag and not a default.
>
> **A forced re-read is not a change**, and the summary keeps them apart: a file whose bytes are what
> they were is counted as `re-read`, keeps its cached cover (the picture cannot have moved), and is
> never reported as `changed`.

### Arguments & options

| Name | Kind | Default | Meaning |
| --- | --- | --- | --- |
| `--area` | option (repeatable) | all | Limit to `music` and/or `audiobooks`. |
| `--skip-cleanup` | flag | off | Skip the junk-file cleanup step. |
| `--reread` | flag | off | Read every file's tags again, ignoring the unchanged-file fast path (slow — see the note above). |
| `--allow-mass-delete` | flag | off | Delete the rows of missing files however many there are — lifts both deletion guards below, for a removal that is meant. |

### Config (`config/mixtape.php`)

- `library.paths.{music,audiobooks}` — absolute server paths per
  area (`MIXTAPE_*_PATH`; default under `/var/media`).
- `scan.extensions` — audio extensions to scan (default `['mp3']`).
- `scan.cleanup_masks` — junk-file patterns for the cleanup step.
- `scan.alert_email` — where a **fatal** scan error, a tripped deletion guard and the
  skipped-files summary are e-mailed (`MIXTAPE_SCAN_ALERT_EMAIL`; empty → log only). The run always logs to the
  `library` channel (`storage/logs/library.log`) and exits non-zero on failure.

> **Unused areas:** leave an area's path **empty (or unset)** to disable it — the
> scan skips it (touching no rows), so a collection with no audiobooks just leaves
> `MIXTAPE_AUDIOBOOKS_PATH` empty. There are no code defaults; the `.env` values are the
> config. A **non-empty** path that isn't a directory is treated as a failure (a
> typo or a dropped mount), so the area isn't silently "found empty" and
> orphan-deleted.

> **Empty-directory guard:** if a configured, existing directory yields **zero
> files while the library still has rows for that area**, the scan refuses to
> prune — it leaves every row intact — on the assumption a dropped mount is far
> likelier than a real mass-deletion. Because that almost always signals a
> problem, it is **escalated like a failure**: logged, e-mailed to
> `scan.alert_email` (`LibraryAreasEmpty`), and the command **exits non-zero** —
> but healthy areas in the same run still scan normally. To genuinely empty an
> area, run the scan with `--allow-mass-delete`, never rely on a scan that found nothing.

> **Mass-delete guard:** the empty-directory guard only sees a WHOLE area vanish. A folder
> under the area that is a mount or a symlink of its own, and is not there when the scan runs,
> leaves the rest of the area in place — so the scan finds thousands of files and calls every
> row beneath the missing folder an orphan. Deleting those is unrecoverable: the cascades take
> their plays, playlist entries, ratings, shares and bookmarks, and when the folder returns its
> files come back as new rows with new ids. So when the rows a scan would delete are **more
> than 50 AND more than 10 % of the area** (`LibraryScanService::MASS_DELETE_MIN_ROWS` /
> `MASS_DELETE_MAX_SHARE`), it deletes **none** of them, still applies everything else it found
> (new, changed and moved files), and escalates like the empty area: logged, e-mailed
> (`LibraryDeletionsWithheld`, with "N of M rows" per area), exit non-zero. Both limits must be
> passed: the floor keeps a small library curatable, the share keeps a large one protected.
> Ordinary curation — an album, a discography — stays under a tenth of a library this size; a
> single long audiobook can be more than a tenth of the audiobook area, and removing one takes
> the flag. If the files should be there, fix the mount and scan again; if they were removed on
> purpose, `app:update --allow-mass-delete`.

> **Resilience:** a file that can't be read is skipped rather than aborting the
> run — but never silently:
> getID3's full diagnosis (errors **and** warnings, e.g. *"garbage data for 49902
> bytes between 522 and 50424"*) is logged to the `library` channel, and if any
> files were skipped the run e-mails an end-of-run summary (`LibraryScanSkipped`,
> each path + reason) to `scan.alert_email`. Skips are non-fatal (exit 0); only a
> structural failure (a configured-but-missing path, a DB error) aborts and
> triggers the failure alert.
>
> **A file whose path cannot be stored is skipped the same way**: a name that is not valid
> UTF-8 (Postgres refuses it — `app:audit`'s encoding check lists every one) or a path longer
> than the 512-character column. Tags are **cut to their columns** instead (255 for names, title
> and composer, 128 for the publisher; a name whose `name_fold` would be longer is cut until the
> fold fits), and a disc or track number outside 1–32767 reads as none — the columns are
> `smallint`. Each of those would otherwise fail the whole area's transaction on Postgres while
> sqlite, which ignores widths, stored it. Malformed files often re-mux clean with
> `ffmpeg -i in.mp3 -c copy fixed.mp3`, after which the next scan imports them.

### Related code

- `app/Console/Commands/UpdateLibrary.php` — the thin command (orchestrate +
  narrate + failure e-mail).
- `app/Services/Library/LibraryCleanupService.php` — the cleanup step.
- `app/Services/Library/LibraryScanService.php` — the content-hash diff.
- `app/Services/Library/Id3TagReader.php` (+ `Contracts/TagReader.php`) — getID3
  tag/stream reading and the audio-frame hash.
- `app/Mail/LibraryScanFailed.php` — the failure alert e-mail; `LibraryAreasEmpty.php` and
  `LibraryDeletionsWithheld.php` — the two guard alerts; `LibraryScanSkipped.php` — the
  skipped-files summary.
- `config/mixtape.php`, the `library` channel in `config/logging.php`.

---

## `app:clean`

Deletes the OS/Samba junk that clients scatter through the library shares —
`._*` (macOS AppleDouble), `.DS_Store`, `Thumbs.db`, `AlbumArt*`, Samba `.@__*` /
`.smbdelete*`, `*.gp5` (masks in `config('mixtape.scan.cleanup_masks')`).

```
php artisan app:clean {--area=*}
```

This is exactly the cleanup step [`app:update`](#appupdate) runs first (unless
`--skip-cleanup`), exposed as a standalone command for sweeping the shares
without a full scan — handy because macOS/Samba re-create these files whenever the
shares are browsed or played from. Both commands call the same
`LibraryCleanupService`, so behaviour is identical; only real files are removed
(never media or `Folder.jpg`), and a missing/empty area path is skipped, not an
error.

### Arguments & options

| Name | Kind | Default | Meaning |
| --- | --- | --- | --- |
| `--area` | option (repeatable) | all | Limit to `music` and/or `audiobooks`. |

### Related code

- `app/Console/Commands/CleanLibrary.php` — the thin command.
- `app/Console/Commands/Concerns/ResolvesLibraryAreas.php` — `--area` parsing +
  narration shared with `app:update`.
- `app/Services/Library/LibraryCleanupService.php` — the cleanup logic.

---

## `app:replaygain`

Measures each library area's loudness with **rsgain** and writes the result **into the files** as
`REPLAYGAIN_*` tags — the measurement the player levels tracks by
([`player.md` → *ReplayGain*](player.md#replaygain--levelling-loudness-between-tracks)).

```
php artisan app:replaygain {--area=*} {--path=} {--threads=2} {-v}
```

### What it does

Runs `rsgain easy -S -m <threads> [-q] <area root>` once per area, stopping at the first failure:

- **easy mode** treats every folder as one album and tags each file with its track gain and peak plus
  the folder's album gain and peak, at the −18 LUFS reference the player shifts from. Do not point it at
  a preset with another target.
- **`-S`** skips what is already measured — per FOLDER: one new file in an album re-measures, and
  rewrites, the whole album, because the album's gain has changed.
- **`-q`** unless `-v`: the progress bar is for a person watching, and under the timer it would be
  thousands of journal lines of carriage returns.

It never touches the database. The files' mtimes change, so the next [`app:update`](#appupdate) reads
the tags in (track ids are kept). Exit codes: `0` measured, `1` rsgain failed or is not installed (the
unit's failure reporter fires), `2` a refused invocation — an unknown area, an area with no directory,
a `--path` that is not a directory, `--threads` outside 1–16.

### Arguments & options

| Name | Kind | Default | Meaning |
| --- | --- | --- | --- |
| `--area` | option (repeatable) | all | Limit to `music` and/or `audiobooks`. |
| `--path` | option | — | Measure this directory **instead of** the library — a scratch copy, for a trial run. |
| `--threads` | option | `2` | How many folders rsgain measures at once (1–16). |
| `-v` | flag | off | Show rsgain's own progress. |

**The first run over a collection is made by hand**, after a verified restore and a trial with
`--path` — it decodes everything and rewrites every file. The procedure is in
[`self-hosting/commands.md` → *Measuring ReplayGain*](self-hosting/commands.md#measuring-replaygain);
the weekly unit is in [`03-production-deploy.md`](self-hosting/03-production-deploy.md#scheduled-replaygain).

### Related code

- `app/Console/Commands/MeasureReplayGain.php` — the command.
- `app/Services/Library/Id3TagReader.php` — reads the tags back (both spellings of the frame names).
- `tests/Feature/Console/MeasureReplayGainTest.php` — the argv and every refusal, rsgain faked.

---

## `app:audit`

Checks the library for everything that can be wrong with it and writes the findings to a
Markdown file to work through.

```
php artisan app:audit {--area=*} {--check=*} {--output=} {--cron}
```

### Why it exists

A collection goes wrong quietly. An album whose numbering reaches past its files looks
complete until you play it; a folder with no cover art shows *some* thumbnail; a file the
scanner cannot index is simply absent, and the album it belongs to reports as short instead.
None of it is visible on screen, and all of it is a query away.

**It reports and never repairs.** Every finding is a tagging or filing decision only the
owner can make — a command that guessed would quietly invent facts about the library, which
is the same reason the scanner refuses to settle a disputed year.

### What it does

Runs 25 checks in four groups — scan drift, library structure, tag hygiene and review
queues — and writes one document: a summary table where every check appears (a clean one as a
row, a skipped one with the reason instead of a zero), then a section per check that found
something, each explaining what the finding means and how to fix it.

**The catalogue of checks, and the design rules behind them, is
[`library-audit.md`](library-audit.md).** It is the page to read before adding a check or
acting on a finding.

Worth knowing here:

- **Scan drift comes first** because every database check is only true as of the last
  `app:update`, and nothing records when that was. A file on disk that has never been scanned
  makes a complete album report as *missing a track*.
- **The disk is walked once.** Three checks want the traversal; a run narrowed to database
  checks never touches the shares at all.
- **Sections are capped at 50 findings** and say how many they left out — the summary's count
  is always the real total.
- A check that also exists as a listing filter **reads that same predicate**, so a tile and
  the audit can never disagree.

### Arguments & options

| Name | Kind | Default | Meaning |
| --- | --- | --- | --- |
| `--area` | option (repeatable) | all | Limit to `music` and/or `audiobooks`. A check outside the scope is reported as skipped, never as clean. |
| `--check` | option (repeatable) | all | Limit to checks by slug (`incomplete-albums`, `mono`, …). An unknown slug is refused and the valid ones printed — falling back to "run everything" would look like the option being ignored. |
| `--output` | option | `library-audit.md` in the **current directory** | Where to write the report. A throwaway working file belongs next to whoever ran the command, not in `storage/` — but a production app root is deploy-owned and not writable by the admin, so pass `--output=~/library-audit.md` there. A leading `~` is expanded by the command, since a shell does not expand one after `=`. |
| `--cron` | flag | off | For a scheduler: say nothing when the findings have not changed, and exit 1 when they have. `--quiet` is taken by Symfony. |

### Exit codes

`0` **even when it finds things** — this is a report, not a linter, and a collection may
legitimately sit with known findings for as long as its owner likes. `2` on an unknown
`--area` or `--check`, `1` when the report could not be written (silently "succeeding" with no
file is the one outcome that would waste real time) — the failure names the directory that
refused it and the user it ran as, since on a deploy-owned root that is the whole story.

Under `--cron` the meaning of `1` changes: it is *the findings moved* — or that **no check ran at
all**, which an `--area`/`--check` pair that does not overlap would otherwise turn into permanent
green silence. See [`library-audit.md`](library-audit.md#on-a-schedule) for the baseline it
compares against — and for why the wrapper should still ping a dead-man's switch as a success.

### The workflow

```bash
php artisan app:audit             # read library-audit.md, fix what it lists
php artisan app:update            # let the database follow — reports renames as MOVED
php artisan app:audit             # confirm the sections have emptied
```

The middle step is the one that is easy to forget, and its absence looks exactly like a broken
player: until it runs, the database still holds the old paths and every file you just renamed
is **unplayable**. Because identity is the audio-frame hash and not the path, the scan reports
renames as *moved* and each track keeps its id — so playlists, play counts and share links
survive. If it reports *new* and *removed* instead, stop and look: a file was not matched.

### Related code

- `app/Console/Commands/AuditLibrary.php` — the thin command.
- `app/Enums/AuditCheck.php` — the registry, which is also the report order.
- `app/Services/Library/Audit/` — the orchestrator, the shared walk, the document, the cron
  baseline, and one class per check.
- `app/Services/Playlists/PlaylistExport.php` + `resources/app/utils/encoding.ts` — the
  exporter the encoding check protects, and the same check in the browser for the export
  modal's per-playlist warning.

---

## `app:playlist`

Fills a playlist with tracks taken at random from the library that is **actually
there**.

```
php artisan app:playlist {name=Testliste} {--user=} {--tracks=12} {--type=music}
```

### Why it exists

To fill a long list quickly with something arbitrary — which is what a test
playlist wants and what a hand-picked one is not. The UI can add to a playlist
from every detail page's hero and from the play queue's menu
(`POST /playlists/{playlist}/tracks`), but that is one track or one subject at a
time.

**A seeder is the alternative, and it is useless on any instance whose collection
is real.** `LibrarySeeder`'s tracks are factory rows pointing at paths no file was
ever written to, so the playlist *looks* right and every row is silently
unplayable; worse, running `migrate:fresh --seed` on a box that has a scanned
collection would throw that collection away to fix it. (That seeder is switched
off in `DatabaseSeeder` for exactly this reason.) This command picks from `tracks`
instead, so whatever `app:update` found on disk is what lands in the playlist,
and pressing play really plays.

### What it does

1. Validates everything *before* writing anything — an unknown user, an unusable
   `--type` or an empty library all bail before the playlist is created, so a
   failed run leaves no half-made playlist behind.
2. Resolves the owner: `--user` when given, otherwise the only account on the
   instance, otherwise an interactive picker. It never silently defaults to "the
   first user" — this box is shared with family and friends, and a command that
   guessed would occasionally fill a stranger's playlist.
3. Picks `--tracks` rows `inRandomOrder()`, so two runs give different playlists.
4. Finds the named playlist for that user, or creates it.
5. **Appends** them in one transaction and prints the playlist's URL.

> **Nothing here is destructive.** It only ever appends, so running it twice
> gives a longer playlist rather than a replaced one, and it is safe against a
> real account's real data. The playlist is matched on `(user_id, name)` — what
> the account already treats as unique — so a second run tops the same list up
> rather than failing on the constraint or making "Testliste (2)".

### Arguments & options

| Name | Kind | Default | Meaning |
| --- | --- | --- | --- |
| `name` | argument (optional) | `Testliste` | The playlist to fill. Created if the account has none by that name. |
| `--user` | option | *the only account, or a picker* | Owner's **username** (`users.name`). |
| `--tracks` | option | `12` | How many tracks to add. Must be ≥ 1. Asking for more than the library holds adds what there is and says so. |
| `--type` | option | `music` | Which kind to pick: `music`, `audiobook`, or `any`. |

### Examples

```bash
# 12 random songs into "Testliste", for the only account on the instance
php artisan app:playlist

# A long audiobook list for a named user
php artisan app:playlist "Hörproben" --user=Ashaltiriak --tracks=40 --type=audiobook
```

### Exit codes

`2` on an unusable `--type` or `--tracks` below 1; `1` when the user cannot be
resolved (unknown name, or no accounts at all) or the library has nothing of the
requested kind; `0` otherwise.

### Related code

- `app/Console/Commands/FillPlaylist.php` — the command (all of it; there is no
  service, because there is no second caller).
- `lang/{de,en}/playlist_command.php` — its console strings.
- `database/seeders/LibrarySeeder.php` — the seeder this exists instead of, and
  why it is switched off.

## `app:db-backup`

```
php artisan app:db-backup {--path=} {--retention-days=} {--keep-all}
```

### Why it exists

Half of this database is disposable and half of it is irreplaceable, and only one
command can tell them apart.

**Disposable:** tracks, albums, artists, genres, authors, narrators. All of it is
derived from the files under `/var/media`, and [`app:update`](#appupdate) rebuilds it
in under a minute. Losing it costs a scan.

**Irreplaceable:** accounts and their 2FA enrolment, invites, playlists, listening
history, player state, audiobook bookmarks, and **share links**. Nothing reconstructs
any of it from disk.

The share links are the sharpest of those. A share id *is* the capability, so a link
already sent cannot be reissued — losing that table means links sitting in other
people's chat windows stop working, with no way to reach whoever is holding them.

Because the derived half dominates the row count and the irreplaceable half is small,
these dumps are megabytes rather than gigabytes, which is what makes a 30-day window
affordable.

### What it does

1. Refuses if the backup drive is not mounted — see the trap below — or the retention window
   is not a whole number of days, at least 1.
2. `pg_dump --format=custom --no-owner --no-privileges` to a `.partial` file.
3. Reads the archive's table of contents back with `pg_restore --list`.
4. Renames it into place only if that succeeded.
5. Deletes dumps older than the retention window, and any stale `.partial`.

**The verify step is the point.** "The file is 4 MB" and "Postgres can read this back"
are different claims, and only the second one is a backup. A name in the backup
directory therefore means *this one restored*, not *this one finished writing* — a dump
cut short by a full disk or a pulled cable is discarded rather than kept.

**Custom format, not `.sql`.** It is compressed already, so there is no second pass to
compress yesterday's dump, and it is the only format `pg_restore` can restore
selectively or in parallel from.

**The password never appears in `ps`.** It goes in a 0600 `PGPASSFILE`, not in
`PGPASSWORD` (readable from `/proc/<pid>/environ` by anything else running as the same
user) and never on the command line.

### Arguments & options

| Option | Default | Meaning |
| --- | --- | --- |
| `--path=` | `config('mixtape.backup.path')` | Where to write. |
| `--retention-days=` | `config('mixtape.backup.retention_days')` (30) | Delete dumps older than this. Must be a whole number ≥ 1 — anything else (a blank env value, `thirty`, `0`, a negative) refuses the run before it dumps or prunes, because cast to a number those are a window of 0 days, which prunes every dump but today's. Not checked with `--keep-all`, which prunes nothing. |
| `--keep-all` | off | Write the dump and prune nothing. |

### The trap it guards

> **An unmounted backup drive fails silently upward, not downward.** `mkdir -p
> /mnt/usb/db-backups` on an unmounted path succeeds — against the *root* filesystem —
> so the backup runs green for months onto exactly the disk it exists to survive the
> loss of. The command refuses when the parent directory is missing, and the systemd
> unit names the mount in `RequiresMountsFor=`. Both, deliberately.

### Related code

- `app/Console/Commands/BackupDatabase.php` — the command.
- `app/Console/Commands/Concerns/RunsPostgresTools.php` — the `PGPASSFILE` handling,
  shared with the restore.
- `config/mixtape.php` → `backup` — path and retention.
- `docs/self-hosting/03-production-deploy.md` → *Scheduled database backup* — the timer, which
  runs `files/mixtape-db-backup` instead of this command: it runs as root, and root runs no PHP
  from a tree the web user can write to. Same dumps, same names, same checks.

## `app:db-restore`

```
php artisan app:db-restore {--file=} {--path=} {--force}
```

### Why it exists

To put one of those dumps back. It is the most destructive command in this project and
the only one that can undo work nobody can redo.

### What it does

1. Lists the dumps newest-first and asks which, unless `--file=` names one.
2. Verifies the archive **before anything is dropped**.
3. Makes you type the database name.
4. `pg_restore --clean --if-exists --single-transaction`.

**Verifying first is the whole design.** `--clean` drops each object before recreating
it, so a truncated dump discovered halfway through would leave a database holding
neither the old data nor the new. The `--list` pass costs milliseconds and turns that
into a refusal that changes nothing.

**Typing the name, not answering a prompt.** "Are you sure? [y/N]" is answered yes by
reflex, and the mistake being guarded against is not doubt — it is restoring the right
dump into the wrong database, which a yes/no question cannot catch because it never
asks *which*.

### Arguments & options

| Option | Default | Meaning |
| --- | --- | --- |
| `--file=` | — | Restore this dump instead of choosing one. |
| `--path=` | `config('mixtape.backup.path')` | Where to look for dumps. |
| `--force` | off | Skip the typed confirmation. **Refused when `APP_ENV=production`.** |

`--force` exists so a development box can be reset from a script. On the live instance
an unattended restore is precisely what must not be possible, so there is no flag for
it — a person reads the name and types it, or it does not happen.

### Notes

> **Put the site in maintenance first** (`mt artisan down --prod`). Not enforced, since
> a restore is also how you recover an instance that is already down — but
> `pg_restore --clean` will fight open connections over the objects it drops.

Run [`app:update`](#appupdate) afterwards if the library has changed since the dump,
since the derived half will describe the files as they were.

### Related code

- `app/Console/Commands/RestoreDatabase.php` — the command.
- `tests/Feature/Console/DatabaseBackupTest.php` — the refusals, which is what is
  testable without a PostgreSQL server.
