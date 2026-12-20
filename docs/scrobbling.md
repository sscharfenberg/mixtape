# Scrobbling — counting a phone's listens

Music played in the browser counts by itself: the player writes a `plays` row once a track has been
heard ([`player.md`](player.md) → _What counts as a play_). Music played on a phone does not, because
the phone plays files of its own — a copy of the library made with `mt sync` — in an app MixTape has
no part in. This feature lets that phone report what it played, so the history, the year in
listening, the play counts and every `popular` mode see one reader's listening wherever it happened.

Read alongside:

- [`player.md`](player.md) → _What counts as a play_ — the row a reported listen becomes.
- [`architecture.md`](architecture.md) — the "no REST API" rule this endpoint is the exception to.

## The shape: a ListenBrainz endpoint, and a scrobbler app on the phone

No Android music player can be taught to call an app of ours, but every one of them tells the system
what it is playing (the media session), and **scrobbler apps** read that and report it to a server.
The protocol they speak to a server of the user's choosing is **ListenBrainz's**, so MixTape answers
in it and needs no app of its own:

| Piece                 | What it is                                                                                         |
| --------------------- | -------------------------------------------------------------------------------------------------- |
| the player            | any player — the guide uses **Poweramp**; it needs no setting for this                            |
| the scrobbler         | any that takes a custom ListenBrainz server — the guide uses **Pano Scrobbler** (free, open source) |
| the address           | `<APP_URL>/api/listenbrainz` — the app appends `/1/…` itself, as it would for listenbrainz.org     |
| the credential        | a **device token** minted on the dashboard (`/dashboard/scrobbling`), one per phone                |

Poweramp cannot report to a ListenBrainz server by itself: its own scrobbling setting only hands
tracks to a scrobbler app on the same phone. Pano is that app, and it reads any player's media
session, so a reader who prefers another player follows the same guide.

**This is the app's one machine-facing endpoint**, and the one exception to "no REST API"
([`architecture.md`](architecture.md)): a scrobbler speaks this protocol and nothing else. It lives in
`routes/api.php`, in Laravel's stateless `api` group — no session, no cookie, no CSRF token — and
`bootstrap/app.php` renders every exception under `api/*` as JSON, so a 404 or a 429 reaches the app
as a body it can read. Errors are worded and shaped as ListenBrainz words them
(`App\Http\Responses\ListenBrainzResponse`: `{code, error}`), because Pano shows the server's sentence.

## The routes

All under `/api/listenbrainz/1`, all behind **`throttle:120,1,listenbrainz`** — one bucket for the
whole endpoint, keyed by address, and it runs before any token is read, so it also bounds a stranger
guessing tokens.

| Route                                       | Answers                                                                     |
| ------------------------------------------- | --------------------------------------------------------------------------- |
| `GET  validate-token`                       | `{valid, user_name}` — Pano's "Verify" button. An unknown token is `valid: false`, not a 401 |
| `POST submit-listens`                       | `{status: "ok"}` — the listens, below                                       |
| `GET  user/{name}/listens`                  | the owner's newest plays, newest first (`count` 1–1000, `min_ts`, `max_ts`) |
| `GET  user/{name}/listen-count`             | the owner's total plays                                                     |
| `GET  user/{name}/playing-now`              | always empty                                                                |
| `GET  stats/user/{name}/artists`            | the owner's most-heard artists in a period (`range`, `count`, `offset`)     |
| `GET  stats/user/{name}/releases`           | … albums                                                                    |
| `GET  stats/user/{name}/recordings`         | … songs                                                                     |
| `GET  stats/user/{name}/listening-activity` | the owner's listens across a period, one bar at a time (`range`)            |

Everything but `validate-token` sits behind `AuthenticateScrobbleToken`, which reads
`Authorization: Token <token>` (the scheme matched without regard to case — Pano sends `token`),
refuses a missing or unknown token with a ListenBrainz-worded 401, stamps the token's `last_used_at`
and hands the owner on through the request's user resolver.

### What the app can read back

Pano's home screen lists the account's recent listens and its total, and its Charts screen the
account's top artists, albums and songs and its listening activity. MixTape answers all of them **for
the token's owner only**: `{name}` must be the owner's own account name (`AuthorizesTokenOwner`), compared
without regard to case as sign-in compares it, and any other name — a real one or a made-up one —
answers the **same** 404 `Cannot find user`, so the endpoint cannot be used to find out which account
names exist. `{name}` takes any characters (`->where('user', '.+')`), because an account name may hold
a slash.

Pages come newest first. `max_ts` pages back in time; `min_ts` alone pages FORWARD and so takes the
listens just after it — read oldest-first and turned round — because the newest `count` above it would
jump over everything beyond one page.

A listen is drawn from the `plays` row: the track's performer as the artist (a chapter's author,
then the record's album artist, when there is none), its album, its title, its length — and
**every key Pano declares, nulls included** (`recording_msid`, `mbid_mapping`), because Pano's JSON
reader refuses a listen that leaves one out. `playing-now` is always empty: nothing here knows what
the phone is playing, and the browser's own player is not a listen until it is heard.

### Charts

Pano's Charts screen asks for four things per period: the artists, albums and songs heard most
(`stats/user/{name}/artists|releases|recordings`, paged with `count` and `offset`) and the listening
activity across the period (`…/listening-activity`). `UserStatsController` answers them, and **a
route it could not read would greet the reader with "this API may not be supported by the server"**
— Pano shows that for any error or unreadable answer from a server of its user's choosing. It asks
for the activity only once the artists chart has a first page.

**The rankings are the year page's** (`App\Services\History\ListeningRankings`, shared with
`ListeningYear`) over the window the period names, so the phone's "this year" and `/history/year`
list the same names in the same order. That carries the app's definitions with it: an artist is
credited as performer and album artist both (`ArtistCredits`), a chapter is listening but never a
song, and a tie breaks on the name and then the id — a total order, which is what lets a chart page
with an offset without repeating or skipping an entry. An album with no album artist names an empty
one, because Pano requires the field; no entry carries a MusicBrainz id, because the library keeps
none, so Pano shows no cover art for them.

**The periods are ListenBrainz's** (`App\Enums\ListenBrainzRange`, `range` on the wire, all time
when absent): a `this_…` range is the period today falls in, the bare words — `week`, `month`,
`quarter`, `half_yearly`, `year` — the whole period before it, and `all_time` every calendar year
from the first listen's. Weeks start on Monday, and every edge is a local midnight on **the
instance's calendar** (`InstanceCalendar`, via `App\Services\Scrobbling\ListeningStats`), the one
the history pages cut their days at.

**The activity is the picked period alone**, in ListenBrainz's bar sizes: a day for a week, a month
or a quarter, a month for half a year or a year, a year for all time, with zeros for days still to
come. The sizes are not ours to choose: Pano derives the chart's unit from the range rather than from
the bars — it titles a quarter's axis "days" and names each bar after the day it starts on — so a
week-long bar would read as one day's listening (its chart scrolls, so ninety-odd bars are fine).
ListenBrainz sends the period before as well, for a comparison its own site overlays; Pano draws
every bar it receives in one row, so there that half would read as listening inside the picked
period. Every listen counts here, a
chapter's too — it is how much the reader listened, the same figure as the year page's months. Pano
names the bars itself from their timestamps in the phone's language; each also carries
ListenBrainz's English name for a client that does not.

Everything is worked out per request, where ListenBrainz precomputes: a reader's listens are hundreds
to a few thousand rows, and a cache would only hide a listen just sent from the chart a reader opens
to check it. `last_updated` is therefore the time of the answer.

## Receiving listens

`submit-listens` takes ListenBrainz's three `listen_type`s:

- **`playing_now`** — Pano sends one when a track starts. Accepted and **discarded**: it is not a
  listen yet, and storing it would count every skipped song.
- **`single`** — one listen, sent once the track has been heard long enough (Pano's own rule: half
  the track, at most four minutes, at least 30 seconds).
- **`import`** — up to **1,000** listens at once (`SubmitListensRequest::MAX_LISTENS`, ListenBrainz's
  own ceiling) — Pano's offline cache flushing.

`listened_at` is when the song **started**, in Unix seconds; it is stored as `played_at` as it
arrives, so a phone offline for a week reports a week of listens at the times they happened. An
instant before ListenBrainz's floor (2002-10-01) is refused, and so is one more than **a day ahead**
of the server's clock — a clock that is simply wrong. Anything less far ahead (a fast clock, a phone
set to the wrong zone) is stored **as reported**, never moved to "now": the instant is half of what
makes a resent listen recognisable, and "now" differs on every retry. A name longer than 1,024
characters is refused, as ListenBrainz refuses it.

### Only the library counts

A listen is stored **only when it matches a file in the library**. Anything else — a song the phone
has that MixTape does not, a stream, the radio — is **counted on the token and dropped**: the
dashboard shows each device's "counted" and "not counted" totals, which is how a reader sees that a
setup works and whether their phone's files are the library's. The guide says so in a callout before
the first step, because a reader who expects their streaming listens to appear would otherwise read
the dropped ones as a fault.

### Matching

`App\Services\Scrobbling\ListenMatcher`. A scrobbler knows only what the player read from the file's
tags — and when the phone's files are a copy of the library, those are the tags the scanner read. So
the match is an **equality on the accent- and case-folded names** the search already keeps
(`name_fold`), never a fuzzy search: a guess that lands on the wrong song writes a play nobody made,
which is worse than a listen that counts nowhere.

The **title** must agree, and then one of:

- the **artist** — the track's performer, the record's album artist, or for an audiobook chapter its
  author or narrator, since a player reports whichever of those the file's artist tag holds; or
- the **album and the length together** (within 3 seconds) — for a file whose artist a player spells
  differently from the scanner (several values joined with a separator getID3 reads another way).
  Either half alone is too weak: a title on its album is a different recording on a compilation, and
  a title of the right length is a cover.

The agreement is asked **in SQL, before the cap** of 50 candidates: a title such as "Intro" is carried
by dozens of files, and a cap on the title alone would weigh whichever came first and miss the file
the listen was.

When several files qualify — the same song on its album and on a best-of — the agreeing artist
decides, then the agreeing album, then the closer length, then the id. The order is total, so a
listen sent twice lands on the same file twice, which is what lets the next rule work.

### Sent twice is one listen

Pano retries a request whose answer it did not see, and an offline cache can resend what already
arrived. A listen is the **same file at the same second for the same reader**: duplicates inside one
batch collapse before the write, and those already stored are found with **one query per batch**
(not one per listen — a flush is a thousand) and left out. A retry is therefore harmless and still
answers `ok`. The counted total moves by what was actually written.

**The look and the write are one step per device**: both run in a transaction that first locks the
token's row, because a retry can arrive while the request it repeats is still inserting, and two
requests that both looked before either wrote would store every listen twice. The lock is the token's
rather than a unique index on `plays`, because the browser's beacon writes there too and has never
promised one row per second.

## Device tokens

`App\Models\ScrobbleToken`, one row per connected device, managed on **`/dashboard/scrobbling`**
(the dashboard's "Phone" entry):

- **`mtsc_` + 40 random characters**, minted by the server (`ScrobbleToken::mint`). The prefix makes
  a leaked token recognisable in a paste or a log.
- **Only its sha256 is stored**, and the lookup is by that hash. The plaintext is in the mint's JSON
  answer and nowhere else: the dialog shows it once, with the address beside it, and a lost token is
  replaced by disconnecting the device and connecting it again. A fast hash is enough because the
  token is 40 random characters — there is no dictionary to slow down.
- **It admits the scrobble endpoint and nothing else.** It is not a session and not a password; a
  stolen phone's token can report listens and read the owner's history through the endpoint, and is
  disconnected in one click.
- **At most ten per account** (`ScrobbleToken::MAX_PER_USER`), checked in `StoreScrobbleTokenRequest`
  and again by `ScrobbleToken::mint` under a lock on the owner's row, so requests sent at once cannot
  each count nine — a phone, a tablet and a spare are three; ten is room without being a stockpile.
- **The mint is JSON through `useHttp`**, never a session flash, for the same reason an invite's link
  is: the session is a database row until it is read. Its dialog's link to the guide opens in a
  **new tab**, because navigating would close the dialog and lose the token it is showing.
- **Disconnecting deletes the row** (`DELETE /scrobble-tokens/{token}`). The phone is refused from its
  next request on; the plays it reported stay, because they are the reader's listening, not the
  device's. A stranger's token answers 404 (`DestroyScrobbleTokenRequest`), so the route cannot be
  used to learn that a token id exists.

Each row shows when the device last reached the server — the first sign that a setup worked, set
the moment Pano's "Verify" is pressed — and its counted / not counted totals.

## The guide

`/dashboard/scrobbling/guide` (`ScrobblingGuidePage`) walks a reader through the whole setup on an
Android phone in seven steps, with download links for both apps (Play Store, Poweramp's own site for
its APK, Pano's GitHub releases), a screenshot of every screen they meet, a troubleshooting list
(never reported, token refused, everything "not counted", reports stopping — Android's battery
optimisation), and how to disconnect. It shows the instance's own address at the top, built from
`APP_URL` like the endpoint itself, because the screenshots show a placeholder.

**The two apps are an example, and the guide says so** in a note beside the "only MixTape songs
count" one before the first step, in its "what you need" list ("a music player, for example
Poweramp") and in its closing "other apps" section: almost any player works, because every player
tells Android what it is playing, and so does any scrobbler that takes a custom ListenBrainz server.
The guide is tested with Poweramp and Pano Scrobbler only, and says that too.

The screenshots are in `resources/app/assets/scrobbling/{de,en}/` as WebP, one set per language, and
the page picks the set by the reader's locale. They were taken on an Android emulator against a local
instance named `mixtape.example.com`, so no real address appears in them. To retake them: an
emulator image with Google APIs; Pano installed from its GitHub release and Poweramp from the APK on
Poweramp's forum (behind Cloudflare and a terms page); the emulator's `hosts` pointing the
placeholder name at the host; and a TLS proxy in front of `artisan serve`, because Pano requires
HTTPS.

## The WAF

On a box running ModSecurity with the Core Rule Set, `submit-listens` is listed in **rule 10001** of
[`modsec-mixtape.conf`](self-hosting/files/modsec-mixtape.conf) — body not inspected — beside the
routes that take id lists, and for the same reason: the WAF counts every JSON leaf as one argument and
refuses a request past 1,000 of them (rule 200007). A listen carries up to twenty leaves (most of them
keys a scrobbler sends as null), and the protocol allows a thousand listens a request, so without the
exclusion a phone flushing a weekend's offline cache is refused before the app sees it — and the
device's counts would show nothing wrong. Every field is validated by `SubmitListensRequest` and
reaches the database only as a bound parameter; the token header is still inspected.

The exclusion lives in the file nginx loads for both of MixTape's vhosts, so installing it is one
copy and a reload ([`self-hosting/05-hardening.md`](self-hosting/05-hardening.md) → *Why the app's exclusions are a file of their own*).
