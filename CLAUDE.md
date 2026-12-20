# CLAUDE.md — MixTape v2

Steering context for this repo. Kept lean on purpose — detailed design lives in the `docs/` folder
(linked at the bottom).

## What this is

**MixTape** is a self-hosted web app that organizes a personal mp3 / audiobook collection and plays it
in the browser. It runs on a **home server** and is **intentionally reachable from the internet** — the
canonical host is the **apex of a real domain**, whose DNS is at Cloudflare (every record DNS only, no
proxy) with `ddclient` on the server keeping its A record on the dynamic home IP, and the router forwards
**only 80/443** — so the owner can share links to music with family and friends. A previous public name
stays a 301 to the apex, because share links naming it are out in chats. Access is gated by auth.

*(The host is **debbie**. Its addresses, disks and everything else concrete are in the private
repository `sscharfenberg/debbie`, checked out at `../debbie` — see **Docs** below.)*

## Load-bearing decisions

**Server**

- Latest stable Debian, minimal install; **LVM** with a **large `/var`** and a small `/home`.
- **Nginx + php-fpm**, HTTPS via **Let's Encrypt (certbot, DNS-01 through Cloudflare)** — no
  certificate depends on port 80; media library at **`/var/media`**.
- **Internet-facing by design** on **443/HTTPS** (clean links), but **only the web ports (80/443) are
  forwarded** — SSH, Samba, and the database stay **LAN-only and must never be exposed.**
- **Back up the media collection before any wipe** — it's the only thing whose loss is permanent (the
  DB is rebuilt from it via artisan in ~40 s). Backups go to a **separate physical drive** and
  **off-site** (restic, nightly, into a repository on each), so neither a system-disk reinstall nor
  the house can take them all. Wipe/repartition only after a **verified** backup — "the
  archive exists" is not "the archive restores". (Concrete disks/labels: `../debbie/infrastructure.md`.)

**App**

- **Inertia.js v3** — controllers pass props straight to Vue pages. **No REST API, no Vue Router, no
  Axios layer.**
- **Vue 3 + TypeScript, composables-first.** **No Pinia for now** (may not need a global store at all).
- Keep Vite, SCSS, and the `vidstack` player; port the `app:update` library-scan artisan chain.
- **Headline v2 features**: user-specific playlists, listen history / most-played, improved
  search/filtering, and **background playback** (auto-advance when the tab isn't focused).

**Auth & sharing**

- Reuse **Fortify** (from the owner's other project). **Open registration disabled** → onboard via
  **one-time, expiring invite tokens**.
- **Two roles, `admin` and `user`** (`App\Enums\UserRole`); the only difference is that an admin may
  mint invites, from the dashboard's invites section (`/dashboard/invites` — the invites THAT account
  minted, a signpost like the shares one). **Only `php artisan app:role <name> admin` grants it** —
  no web request, and `role` is not fillable. The column defaults every account to `user`, so the
  operator promotes themselves once. The client reads the CAPABILITY (`auth.user.canInvite`), never
  the role. A demoted admin keeps the page (no mint button) to withdraw what they sent. An invite's
  link is shown once and minted as JSON (`useHttp`), never through a session flash: the session is a
  database row until it is read.
- **Signed / temporary URLs** let friends play a shared song/album **without an account** (the headline
  use case).
- **2FA is optional — each user's choice, never forced.**
- **Passkeys are a second way in, never a replacement** (`docs/passkeys.md`): the password always keeps
  working, a passkey sign-in skips the 2FA code, and the only advert is the welcome toast after a
  PASSWORD sign-in by an account with none. The passkey is bound to `APP_URL`'s host — **changing the
  canonical host strands every passkey** (passwords still work; readers add new ones).

## Conventions for Claude

- **Phase order matters**: server before app.
- **Destructive ops on the server are high-stakes** — anything that wipes/repartitions comes _after_
  verified backups. Confirm before irreversible steps.
- **Prefer the new idioms** (Inertia + composables) over the legacy API / Vue-Router / store-everything
  patterns, even when porting.
- **Dev's frontend comes from the WORKSTATION'S Vite server — none runs on debbie.** Whenever the
  dev site is brought up (`artisan up` / `mt artisan up --dev`), start `npm run dev` here, in the
  background, and keep it running for as long as dev is up; stop it when dev goes down again. A
  browser that opened any dev page with `?dev-server=on` once (a cookie, 30 days) loads the
  frontend from it (`UseLocalDevServer`, dev's `DEV_SERVER_URL=http://localhost:5173`), so a frontend
  edit shows at once with nothing uploaded — every other browser gets dev's last `build-only`, and
  PHP, Blade, `lang/*.php` and the icon sprite still need an upload. Same model as cantrip's staging.
  - **Start** with Bash `run_in_background` (`npm run dev`), and stop it by that task's id, never
    with a `pkill`. It refuses to start while `:5173` is taken (`strictPort`) — that is somebody's
    running dev server; leave it be and use it.
  - Stopping it cleanly lets the Laravel plugin delete the workstation's `public/hot`; check it is
    gone, because a stale one points every LOCAL asset at a server that is not there.
  - A blank dev page in an opted-in browser means the dev server is not running here.
  - Never put a dev server, a port or a proxy for one back on debbie: it listens on this machine's
    loopback alone, which is why debbie needs no firewall rule for it.

**Tests — write them.** Every change that adds or alters behaviour gets sensible test coverage, at
the cheapest layer that can actually answer the question. Three layers, none interchangeable:

- **Server → PHPUnit** (`php artisan test`) in `tests/Unit/` + `tests/Feature/`. Anything the server
  decides: authorization, validation, query shaping, and the Inertia props a page receives
  (`assertInertia`).
- **Frontend unit → Vitest** (`npm run test:unit`), colocated **beside the source** as `*.test.ts`
  (`utils/formatting.test.ts` next to `utils/formatting.ts`) — the same rule as page-local
  components. Pure logic, composables, and a component's own behaviour.
- **End-to-end → Playwright** (`npm run test:e2e`) in `tests/e2e/` (`guest/` = no session, `app/` =
  signed in). Anything that needs a real browser: navigation, history, the URL as state, CSP, media
  playback, keyboard journeys. Specs import `test` and `expect` from **`tests/e2e/support/test.ts`**,
  never from `@playwright/test`: its fixture fails any test on a CSP violation, and the server runs the
  app's policy enforced. **The CSP is the app's** (`ContentSecurityPolicy` middleware, a per-request
  nonce), so a new inline `<script>` needs `nonce="{{ Vite::cspNonce() }}"` (`architecture.md` → *Stack*).

The scripts in `docs/self-hosting/files/` have a suite of their own: **bats-core**
(`npm run test:shell`, macOS only, `brew install bats-core`) in `tests/shell/` — the workstation's
`mt sync` (`mt-sync.sh`, plus `mt`'s branch into it) and the server's `notify` and `waf-report`.
`mt-sync-device.bats` writes to a real phone and is opt-in — **run
`MT_SYNC_DEVICE_TESTS=1 npm run test:shell` after any change to `mt sync`'s adb half**, because the
fake device is APFS, and the phone's casefolded storage and kernel name cache are what two real runs
failed on.

Two rules worth stating outright, because both cost real effort when got wrong: **don't
component-test Inertia pages in Vitest merely to re-check their props** — `assertInertia` already
covers that contract, so test a page for what PHP cannot see (locale formatting, an untagged field
disappearing) and cover the journey with a Playwright spec. And **don't fake what only a browser
has** — if a test needs layout, scroll position or a real `IntersectionObserver`, mocking it just
asserts the mock; that work belongs in Playwright.

`npm run build` gates on lint and `vue-tsc`, **not** on tests — run the suites yourself before
calling a change done. Setup, helpers, layer-choice guidance and the traps (module-singleton leakage,
Fortify's cache-backed login throttle, the stale `public/hot` that blanks every asset, the randomly
re-seeded E2E library) are documented in [`docs/testing.md`](docs/testing.md) — **read it before
writing tests in this repo.**

**An ARTIST is credited two ways, and "their songs" is the UNION.** `tracks.artist_id` is the
performer tag; `collections.album_artist_id` is who the record is by. Neither set contains the
other — a compilation holds their track without being their album, and their own album holds a
"feat." credit that tags as a **separate `artists` row** ("Bring Me The Horizon feat. BABYMETAL").
Measured on the live library: 570 tracks across 29 artists, and for some the second arm is their
whole catalogue — "Motorhead" owns a record whose files all tag "Motörhead" and read as one album,
no songs. **`App\Services\Music\ArtistCredits` owns the rule; nothing re-derives it.**

- **`albums` is the exception and stays narrow** — an artist's discography is what they are
  credited with (`Artist::albums()`), never every record a track of theirs turns up on. So
  0-albums-beside-N-songs is a real reading, and so is the reverse.
- **Spelled as a `(track_id, artist_id)` relation, not an `OR` over two columns** — an `OR`
  spanning `tracks` and `collections` is answerable from neither table's index, so Postgres
  sequentially scans `tracks` once per artist: **1.9 s against 12 ms** for the artists listing.
  It is a `UNION`, not `UNION ALL`: a track credited both ways is the normal case (9,379 of 9,949)
  and would otherwise double every ordinary artist's totals.
- **Sortable columns take `totalsPerArtist()`, one grouped `leftJoinSub`** — never the correlated
  form, which re-probes the union per row (366 ms against 12 ms). Same trade `PlayCounts` documents.
- **The dominant GENRE is still read off `tracks.artist_id`**, because it is a fact about what
  somebody performs. A compilation owner therefore has songs and no genre — deliberate.
- The songs tab's **artist column is conditional** on `ArtistController::hasGuestCredits`, decided
  over the whole catalogue so it cannot appear and vanish while paging. On 612 of 641 artists the
  column could only repeat the name in the hero.
- `tests/Feature/Music/ArtistCreditsTest.php` asks every reader of the definition at once — page,
  queue, listing, widget, playlist, ticked rows, share, play counts. Their own feature tests would
  all stay green while it drifted.

**Validation & authorization — FORM REQUESTS, never inline.**
Every endpoint that validates input or guards a subject gets a class in
`app/Http/Requests/<Area>/<Verb><Thing>Request.php`, type-hinted in the action. Controllers do not
call `$request->validate()`, do not wrap anything in `precognitive()`, and do not `abort_if` /
`abort_unless` on the routed model — a controller says what happens, the request says what is
allowed to reach it.

- **`rules()` / `messages()` / `attributes()`** live there. Precognition needs nothing extra: a
  FormRequest filters its own rules to `Precognition-Validate-Only` and short-circuits with a 204
  when they pass, so the old `precognitive(fn () => $request->validate(…))` wrapper is redundant.
- **`authorize()`** is where ownership and subject-kind checks go. The routed model is already
  resolved (binding is substituted in middleware), so read it with `$this->route('playlist')`.
- **Override `failedAuthorization()` to `abort(404)`** wherever a 403 would confirm that a row
  exists — this instance is internet-facing and shared, so "you may not edit that" is a
  disclosure. 403 is only right when the caller already demonstrably knows the subject exists.
- **`prepareForValidation()` cleans input BEFORE the rules see it** (trimming, `''` → `null`), so
  `unique` and `max` measure what will actually be stored, and `validated()` is what the controller
  writes.
- **Share along the axis that repeats** — traits in `Requests/<Area>/Concerns/`, not a base class:
  fields are shared by create+update while ownership is shared by edit+update, and one inheritance
  chain cannot express both. Declare the seam `abstract` rather than resolving a collision with
  `insteadof`.

Two things deliberately stay inline, because they are neither validation nor authorization: a
resource that turns out to have no file (`abort_if($path === null, …)` in the cover routes — only
the service knows, after the model is in hand), and `app/Actions/Fortify/*` (Fortify resolves those
itself and hands them arrays, so there is no request to inject). Account deletion is NOT one of
them: `DeleteAccountRequest` checks the password with `current_password`, and its `fetch()` caller
sends `Accept: application/json`, which is what makes the 422 arrive as JSON.

**Rate limiting — every `throttle:` gets a third argument.**
`throttle:max,decay` keys its bucket on the **caller alone** — the user's id, or the IP for a guest
— with the route playing no part, so unprefixed throttles all share **one counter per reader** and
the route with the lowest ceiling is refused first, for traffic that never touched it. Name the
bucket after the route (`throttle:10,1,album-download`). Named limiters (`throttle:login`,
`throttle:auth-mail`, `throttle:two-factor`) already have their own keys and need nothing.
`tests/Feature/RateLimitBucketsTest.php` fails the suite if a numeric throttle turns up bare.

**…and `throttle` is OUR middleware** (aliased in `bootstrap/app.php` to
`App\Http\Middleware\ThrottleRequests`), which counts a form's **validate-only Precognition
traffic in a bucket of its own** at five times the route's ceiling. Nothing to write per route —
but know that it is happening, because it changes what a number on a route means: `throttle:30,1,…`
in front of a Precognition form is 30 **saves**, not 30 requests. A ceiling that was inflated to
leave room for live validation (`register`, `password-reset`) is now only covering writes and can
be reconsidered on its own terms. Two traps it exists because of, both measured: a
Precognition form validates against **the route it submits to with the same verb**, so typing spends
the save's allowance (a 2-field form costs three per save); and a *named* limiter cannot separate
them by branching inside the callback, because its counter is keyed `md5($name . $limit->key)` — two
arms passing the same `by()` are one bucket with two ceilings. `isPrecognitive()` is also the wrong
question in a limiter: it reads an attribute set by `HandlePrecognitiveRequests`, which runs *after*
the throttle. Pinned in `tests/Feature/PrecognitionThrottleTest.php`.

**Linting the frontend** — use **`npm run lint`** (runs ESLint then Stylelint, both with `--fix`,
then `npm run i18n:check` — translation keys the code uses that `de.json` / `en.json` lack, dynamic
ones included; `-- -v` lists the patterns it resolved).
Don't invoke `eslint` / `stylelint` directly. `npm run build` runs the same lint first, so a lint
error fails the build before anything compiles. **Always run `npm run lint` after editing any
frontend file (Vue / TS / SCSS) — before calling a change done — so the build stays green.**

**Pages (Inertia)** — every page is its own directory with a `*Page` entry file:
`pages/Home/HomePage.vue` (not `pages/Home.vue`). Page-local parts (components, composables, tests) sit
**directly beside** the page file — **never in a `components/` sub-directory.** A page's own children are
already scoped by living in its folder; bucketing them one level deeper only adds a hop when reading the
page. Sub-folders are for a *nested route* (`Songs/Song/SongPage.vue`) or a self-contained feature block
(`Dashboard/TwoFactor/`), named after the thing — not after the kind of file.
Controllers render the explicit path — `Inertia::render('Home/HomePage', …)` — and prefer an invokable
(`__invoke`) controller for single-action pages. Full rationale:
[`docs/architecture.md`](docs/architecture.md) → *Frontend conventions*.

**Never `prefetch` a link that leads to a FORM.** A hover
prefetch whose response lands *after* you have navigated to that same URL is applied to the page you
are now on — `Response.handlePrefetch()` calls `handle()` whenever the URL matches the current
location — and that swap does not preserve state, so Inertia's Vue adapter **re-keys the page
component**: `setup()` runs again and every `ref` on the page goes back to its prop. In a form that is
silent data loss, because Inertia's `<Form>` serialises the DOM at submit, so **the value the server
sent is what gets saved.** It cost one full E2E run in five for weeks and presented as a stale row on
a listing, nowhere near the cause; the `<form>` element was measured being replaced 12–20ms after a
field was typed into. A click that outruns Inertia's hover timer is what does it — the click sends its
own request, so the prefetch is never consumed — which Playwright does on every `click()` and a fast
human does often enough. Warming a form buys ~150ms on a page a reader then sits on for seconds.

- **`useRemember` is the complement, not the alternative** — it makes a page's own state survive
  being re-created from any cause (`router.remember` → `replaceState` updates the in-memory state
  synchronously, so a remount a tick later still restores it). `PlaylistMetadataPage` uses it.
  **Never remember a secret**: it is written into the history entry, so a password or a 2FA code must
  stay out of it — for those forms, not prefetching is the whole fix.
- **How it is enforced:** `LabelledLink` warms only when its caller passes `prefetch` — off by
  default, because a link cannot tell from its own shape what is at the other end — and `UserMenu`'s
  guest entries to `/login` and `/forgot` carry none, nor does its `/dashboard`, a page of forms. `/playlists/create` and `/dashboard/invites`
  (whose mint form is a dialog) are plain links. The breadcrumb takes the opposite default: a crumb
  warms unless the page declaring it passes `prefetch: false` (a field of `BreadcrumbItem`), which
  every page under `/dashboard` does for its crumb back to the dashboard. `docs/testing.md` → the
  traps index has how the mechanism was pinned down.

**Design tokens (SCSS)** — three layers, two hard rules. **Every** token group is identical:
**global tokens → contextual partial (per component) → consumed by SCSS/Vue.** Applies today to
`colors/`, `sizes/`, `z-indexes/`, `typography/`, `timings/`; future groups (`shadows/`, …) are created
the same way. Full guide: [`resources/app/styles/abstracts/README.md`](resources/app/styles/abstracts/README.md).

- **Rule 1 — never `@use`/read a global token (`_global-*-tokens.scss`) outside its token group.** Globals
  are the raw palette/scale (`$grey`, `$radius`, `$scale`, …) and stay private.
- **Rule 2 — contextual _colour_ tokens pick globals; they never mint a colour.** The only maths allowed
  on a global colour is a trivial **opacity** tweak (`color.adjust($alpha: …)`). Any new hue —
  lighten / darken / saturate / shift (`color.scale`, non-alpha `color.adjust`) — is pre-computed **in the
  global palette** as a named entry and consumed via `light-dark()` / `map.get()`. That's why `$retro`
  stores each hue as a baked `("light": …, "dark": …)` pair and the WCAG-tuned control glow is its own
  named entry (`c3`), not a per-component re-scale of `c2`. Sizes/z-indexes usually **pick from a
  scale** (`map.get($scale, …)`) and round/step off `$base` — but, unlike colours, aren't confined to it:
  a size token may also hold a plain literal (`2rem`) or a CSS keyword (`auto`) when that's what the
  component actually needs. It's still one named decision in one place; only the **colours** rule is
  hard (never mint a colour outside the global palette).
- To give something a colour, size, or z-index, **create a contextual partial**
  (`colors/components/_button.scss`, `z-indexes/components/_main.scss`) that `@use`s the globals and
  **picks/themes** the value (`light-dark()`, `map.get($scale, …)`, opacity-only `color.adjust()`), then
  `@forward` it from that folder's `_index.scss` (one line).
- **Tokens are scoped to a component, never to a page.** The `pages/` layer exists and is
  **deliberately empty**: whatever a page looks like it owns belongs to one of its own components (the
  song page's hero is the shared `components/_hero-section.scss`), and where a page needs a value of its own it reads
  the token of the component that already defines it (`s.$c-card "gap"` for the gap between blocks)
  rather than minting a duplicate to keep in step.
- Components and pages **consume only contextual tokens** via the entrypoint: `@use "Abstracts/colors" as c;`
  → `c.$c-button`; `@use "Abstracts/sizes" as s;` → `s.$c-button`; `@use "Abstracts/z-indexes" as z;`
  → `z.$c-main` (`c-*` = component). Timings use `@use "Abstracts/timings" as ti;` → `ti.$c-*`.

**Motion (transitions & animations)** — **every `transition` must live inside
`@media (prefers-reduced-motion: no-preference) { … }`**, so a user who asks to reduce motion gets none.
The guard is written positively (motion is *opt-in* via `no-preference`) rather than as a `reduce`
opt-out, so motion is also off wherever the preference is unknown/unsupported. Continuous decorative
`animation`s (e.g. the rotating icon) take the same guard. Durations always come from the `timings/`
tokens (`ti.$c-*`), **never raw `ms`/`s`**. One deliberate exception (by design, not omission): the
**loading spinner keeps turning even under reduced motion** — a frozen spinner reads as broken — but it
runs *much slower by default* and only switches to the lively duration under `no-preference`.

**DOCUMENTATION IS NOT AGENT MEMORY.** `docs/*.md` and code comments are written for a person — or an
agent — meeting this project for the first time, who does not care what changed last week. **Anything
you want remembered because you would otherwise forget it belongs in THIS file**, not in a doc or a
docblock. Concretely, three things never go in documentation or comments:

- **A changelog.** No "it used to be X, now it is Y", no "this was a bug until …", no "reported by",
  no "extracted from Z when the second caller arrived". Git already stores that, and a reader who
  wants it can `git log -p`. State what the code does and why *that* is right. Where the rejected
  alternative is the point (why a content hash rather than a path, why a row rather than a signed URL),
  write it as a choice between options — never as a diff against an earlier version of the file.
- **Dates and provenance.** No `(2026-08-13)`, no "built …", no "the owner's call", no "verified on".
  A date beside a claim tells a reader nothing except that somebody needed a reminder; it also rots,
  and it invites the reader to distrust anything undated. If a fact was *measured*, keep the
  measurement and drop the day it happened on.
- **Status.** No "still to come", no "not built yet", no checklists of what is done. The absence of code
  is what says a thing does not exist. A *deliberate* omission is different and worth keeping — say
  what is not there and why it never will be, without a date or a tick-box.

**Comments (docblocks)** — **every named function, method, and constructor in `.php`, `.ts` and `.vue`
files carries a docblock stating both *what* it does and *why*.** The "why" is the load-bearing half —
the part the signature doesn't already tell you: a design-doc reference, a race it guards, an ordering
that matters, a platform quirk it works around. The bar is **no named declaration left uncommented**;
after editing, re-check (grep `function ` and eyeball that the line above each hit is a comment).

- **Prose, not just tags — because Pint strips tags.** Pint's default preset prunes "superfluous"
  `@param`/`@return` tags (types it can already read from the signature), so a comment made *only* of
  tags silently vanishes on the next format. Put the explanation in a sentence; keep `@param` only for
  the things a type can't say (an array *shape*, units, "already truncated by the caller").
- **Closures and other non-named functions need not be commented** (inline callbacks, `fn () => …`,
  `DB::transaction(fn …)`, `RateLimiter::for(…)`, a `->map()` body). They *may* carry a comment when
  genuinely subtle, but they're normally explained by the surrounding code and the enclosing function's
  docblock — annotating every one is just ceremony.
- **Trivial declarations get a one-liner, not a paragraph** — a DI-promotion constructor
  (`__construct(private readonly Foo $foo)`), a plain accessor, a value-object/DTO constructor sitting
  directly under a thorough class docblock. Keep it to a single `/** … */` line, and make that line carry
  a *real* reason (why the dependency is injected, why the DTO is all-`readonly`, what an accessor totals)
  rather than restating the class docblock right above it. A comment that only repeats is noise: drop the
  paragraph, keep the one useful sentence.
- **Vue / TS SFCs — the same rule in SFC shapes.** Every `.vue` file opens its `<script setup>` with a
  **component banner** (`/**** … ****/`) saying what the component is and why / how it behaves — a
  `<style>`-only file with no `<script setup>` needs none. Every **`defineProps` field** carries an inline
  `/** … */`, as does every **exported `type`**. **Named operations** — `computed`s, event handlers,
  `const fn = () => …`, composable functions — get a what/why docblock (trivial ones a one-liner). A bare
  one-off state `ref` (`const open = ref(false)`) and inline `<template>` callbacks fall under the closures
  exemption above. A composable `.ts` module documents its exported function *and* its return type. (There
  is no Pint on the frontend, but `npm run lint` runs on every frontend edit — see *Linting the frontend*.)

## Agreed but not built

Features the owner has asked for and wants kept. **This list lives HERE and not in
`docs/`** — a doc saying "still to come" is exactly the status-writing that section forbids, and
the absence of code is what says a thing does not exist. Delete an entry when it ships; the
code and its tests then say the rest.

**`.m3u8` for UTF-8 exports.** Not settled: whether Android's stricter readers want the file named
`.m3u8` when its bytes are UTF-8 (the convention) rather than the `.m3u` this always writes. It is a
one-line change in `PlaylistExport::filename()` if a device actually needs it — don't build it on the
convention alone. Export presets now name the device, so the preset is where such a decision would
hang if a real reader turns out to need it.

## Docs

> **The split is generic-vs-specific.** This repo is public. **Reproducible** server documentation —
> anything another person could follow on their own hardware — is **tracked** in `docs/self-hosting/`
> and uses placeholders (`<your-domain>`, `<server-lan-ip>`). Everything about **this one box,
> debbie** — LAN topology, MACs, the real domain and its DNS zone, disks, secret locations, the live
> configuration — is in the **private repository `sscharfenberg/debbie`**, checked out beside this one
> at `../debbie`. Read its `CLAUDE.md` and `infrastructure.md` before any work on the server.
>
> **The host name `debbie` and that repository's name may appear in tracked files; nothing else
> concrete does** — no LAN address, MAC, or the live domain. When adding server material, ask which
> half it is: the transferable lesson goes in `self-hosting/`, the concrete state in the debbie
> repository. Most changes touch both.

**Self-hosting guide (tracked — `docs/self-hosting/`):** the full path from bare hardware to a public
instance, written for someone else's server.

- `README.md` — overview, the order to work in, and a **gotchas index** (symptom → cause → where).
- `01-requirements.md` — hardware, OS, LVM, stack, network/exposure, security posture + the *why*.
- `02-host-setup.md` — Debian, networking, firewall, SSH, PostgreSQL, nginx/PHP, Samba, LAN TLS.
- `03-production-deploy.md` — the `mixtape-deploy` ownership model and the Step-0 build of the site.
- `04-going-public.md` — domain + DNS (Cloudflare, ddclient), port-forward, firewall widen, certbot
  DNS-01, changing the canonical host, mail + SPF/DKIM/DMARC + inbound routing, fail2ban, backups
  (restic to the backup drive and B2) and their alerting. **Auth must be in force before any exposure.**
- `commands.md` — **not a step, a reference**: the commands you run once the box exists. Two scripts
  on the server (`mixtape-prod-deploy`, `mixtape-dev-deploy`, plus artisan-as-www-data and the
  by-hand first ReplayGain run), and on the
  workstation one **macOS-specific** command, `mt`, whose `mt sync` copies the collection onto a disk
  or a phone. Anything about running a command rather than building the box belongs here, not in `03`.
- `files/` — installable configs (nginx vhost, fpm pool, rate-limit zones, sudoers, deploy scripts,
  `.env` template), all with placeholders. Also the three **workstation**-side files: `mt.sh` (ssh
  wrapper — `mt artisan down --dev`, `mt artisan migrate --prod`, `mt deploy --prod`), `mt-sync.sh`
  (media sync — `mt sync music /Volumes/<label>/`; sourced by `mt`, installed beside it, refuses
  `--dev` / `--prod`) and the zsh completion `_mt`, which covers both.

**This box (private — `sscharfenberg/debbie`, checked out at `../debbie`):**

- `infrastructure.md` — the live box: LAN topology, disks, services, both apps on it, secret
  **locations**.
- `snapshot/` — the box's configuration as of the last `debbie-pull`, with `permissions.txt` and
  `acl.txt` beside it.
- Its issues — the open work on the box.

**App:**

- [`docs/architecture.md`](docs/architecture.md) — how the app is wired: stack rules, access model, page/component conventions.
- [`docs/testing.md`](docs/testing.md) — the three test layers (PHPUnit / Vitest / Playwright): where
  tests live, how each is set up, which layer to reach for, and the traps each one hides.
- [`docs/player.md`](docs/player.md) — the player: why a native `<audio>`
  rather than vidstack, the stream route's Range + `X-Accel-Redirect` halves, the background-playback
  constraint no library removes, and the four things the build itself settled.

  **The LISTENING HISTORY lives here too** (`/history`): the `plays` rows
  themselves rather than a count of them. It **pages over DAYS** (25 a page, fixed) rather than
  over plays — **the INSTANCE'S local days**, cut at the midnight of `mixtape.timezone`
  (`MIXTAPE_TIMEZONE`, a canonical IANA name, default UTC) while storage and `app.timezone` stay
  UTC. **`App\Support\InstanceCalendar` is the one conversion** (history days, the year, "this
  year"): days are bucketed in PHP from the reader's `played_at` column and a page's plays are
  fetched with a **range** of stored instants between two local midnights — one code path sqlite
  and Postgres both run, never an `AT TIME ZONE` branch, never `date(played_at)` (that is the UTC
  day). An invalid zone throws there, so only the two history pages 500. The page gets `timezone`
  and the rows format their clocks in it. Its way in is the `hasPlays` shared boolean,
  the same gate `hasShares` has — **and that `has` prefix is a RULE**: a page's own props are merged
  OVER the shared ones, so a shared key any page also sends is silently replaced on exactly those
  pages. `plays` is what six detail pages call their PlayCounts pair and `shares` what
  `Dashboard\SharesController` calls its list, so both booleans are named for the QUESTION they
  answer. The symptom is a menu entry that vanishes on some pages and comes back on others, with
  nothing failing anywhere. A row is a LINK — nothing on the page starts audio — and it carries
  a chapter's **author** where a queue entry carries an artist. **`Track::$type` is already the
  enum off a model**; `QueuePayload`'s `(string) $track->type` is for a raw query row and throws
  here.

  **The YEAR IN LISTENING lives here too** (`/history/year/{year?}`, `App\Services\History\ListeningYear`):
  the same `plays` rows summed by the instance's calendar year (`InstanceCalendar`, as above).
  **Same grain as every other count** — a listen per track played, an artist via `ArtistCredits`, a
  chapter is time but never a song — and **audiobooks rank by seconds**, not listens. Months,
  busiest day and streak come from ONE read of the year's listens bucketed into local days, so they
  cannot disagree; rankings break ties on name then id, and live in `ListeningRankings` (any window
  of time), which the phone's charts read too — never re-derive a ranking beside it. The month
  chart measures TIME and pins its peak label inwards at either end of the year (centred over
  December it overflowed a phone's card).

  **The SLEEP TIMER lives here too**: a fourth row in the settings popover rather
  than a modal, three surfaces over its life (a moon on the gear while it is a *setting*, the row's
  readout on demand, a cancel-pill over the bar once the fade makes it an *event*), and the two rules
  it turns on — **the fade is an attenuation, never a write to the level** (`setOutputAttenuation`,
  or it persists its way to silence and flashes the volume HUD every second), and **the clock is the
  authority, never a count of ticks**, because the hidden tab it is built for throttles both of its
  tick sources. End-of-chapter is a separate mode with no fade, read once per boundary and gated on
  `QueueTrack.isChapter`.

  **REPLAYGAIN lives here too**: rsgain (`app:replaygain`, weekly, easy mode at **−18 LUFS**) writes
  the tags INTO THE FILES, the scan reads four `tracks` columns, the queue entry carries `replayGain`
  only when measured, and `usePlayerReplayGain` applies it. **rsgain writes UPPERCASE `TXXX` frames,
  which getID3 does not parse into `replay_gain`** — `Id3TagReader` reads the TXXX text itself and
  never `replay_gain`, which also holds the LAME header's encode-time gain. The player shifts +4 dB
  to −14 LUFS, caps a boost by the peak (none without a peak, ×4 at most), takes the ALBUM gain when
  shuffle is off and a neighbour shares album name AND album gain, and **holds the scope per track**.
  A turn-down is `setOutputLevelling` (never the level); a boost is a GainNode in the analyser's
  graph, routed only when needed, **only while the page is visible and only once the element plays**
  (a resume with no gesture may never settle and would wedge the bars' routing too). The first run over a
  collection rewrites every file and is made by hand after a verified restore and a scratch trial
  (`self-hosting/commands.md` → *Measuring ReplayGain*) — never by the timer, and never killed.
  **The files are shared by dev and prod, so one run serves both** — but each database learns the
  tags only from its own scan, and a scan on OLDER code consumes the changed mtime without reading
  them (then only `app:update --reread` recovers). Deploy and migrate BOTH sites first — and make the
  first scan after the run a `--reread` anyway: `-S` skips folders an older tool already tagged, whose
  untouched mtimes a plain scan never re-opens. Here that is 107 folders (907 files), measured again
  without `-S`, so every file carries rsgain's own tags.
- [`docs/play-queue.md`](docs/play-queue.md) — the play queue:
  what it holds, the panel and reordering, **shuffle** (the bag, the walk, what resets it, why none of
  it is stored — and why a small queue looks deterministic), and its **storage** — the trimmed payload,
  the separate pointer key, writes coalesced behind a flush-on-hide, and what a browser's storage
  budget actually allows.
- [`docs/now-playing.md`](docs/now-playing.md) — the Now Playing page: four
  rows over the live queue. Why "what plays next" needed the shuffle **pre-draw**, why the extra track
  facts are fetched rather than stored on the queue, and the EQ visualiser — **measured, not argued**:
  `/dev/audio-probe` proved routed audio survives screen-off (away 215s, advanced 215s), so the
  analyser is wired directly with no toggle. Also records what no test can see (Playwright runs
  Chromium muted, so the bars never move in CI).

  **PARTY MODE lives here too** (§5, `pages/NowPlaying/PartyMode/`): fullscreen visualiser + a
  prev/current/next box. **Visualisers are PLUGINS in a registry** (`visualizers.ts` — a module and
  one line; built in, never loaded at runtime, because foreign JS on this origin is XSS and the CSP
  refuses it). Its audio is **`openAudioTap`**: a second AnalyserNode hung off the ONE source node —
  never a second `createMediaElementSource` (throws), never connected onwards (doubles the output),
  released by name (a bare `disconnect()` cuts the speakers). **Focus goes back only after
  `exitFullscreen()` resolves** — Chromium makes everything outside a fullscreen element inert, so an
  earlier `focus()` is silently refused. **Seven visualisers**, the picker defaulting to RANDOM (a new
  one every 3 minutes, choice kept in localStorage). One-shader plugins go through
  `Shader/shaderPlugin` — and every picture must end in GLSL `finish()` (the bounded beat lift) and use
  `ramp()`, never colours of its own. Both tunnels share `WindingTube/` (CPU-sampled path + per-pixel
  near-to-far ring walk — the fix for the "worm"). The EQ warp's ring length must divide the history
  buffer exactly in BINARY (float32 seam otherwise). Julia's constant rides the main CARDIOID's edge —
  a circle of constants crosses "dust" regions that render nearly black.
- [`docs/audiobooks.md`](docs/audiobooks.md) — the Audiobooks area: three
  pages, and the one thing music does not need — **per-book resume**, so a 673-chapter book picks
  up where you left it while three others stay in flight. Records the schema change it turned on:
  **an audiobook's author lives on the CHAPTER**, beside the narrator, because TCOM is a per-file
  tag and an anthology uses it per story — measured, "Necrophobia 1" names six authors across 32
  chapters and was scanning as six separate books. So a book has no owner column and dedupes on
  its title alone.

  **The relations are `belongsToMany` over `tracks`** (the chapter is a pivot, not an intermediate
  owner — `hasManyThrough` returns zero), and **every column they name must be qualified**:
  `->count()` counts pivot rows, `->pluck('name')` is ambiguous. Also why the entry page is a
  cover grid rather than a DataTable, why a chapter row plays the WHOLE BOOK from that point, and
  why the chapter routes are flat.

- [`docs/browse-stats.md`](docs/browse-stats.md) — the stats strip above a listing, on all four of
  them now (songs, albums, artists, genres). The rule it rests on is that a tile's COUNT and the table
  its link opens are **one predicate** (`SongFilter` / `AlbumFilter::apply`) — written twice they drift, and the
  drift reads as a wrong number rather than a wrong filter. A registry per listing (the enum's
  `cases()` is the display order, its value is both the `?filter=` value and the i18n key), the href
  decided server-side in three readings (in / out / none at zero), and counts that describe the WHOLE
  listing so they hold still while a reader works through one.

  **Choose the questions against the real library.** Measured here: songs with no embedded cover **0**,
  no genre / artist / album / year **0**, mono **0** — the collection is meticulously tagged, so every
  tag-hygiene tile is a slot spent on nothing, while under-192kbps is **1,165**, one-track albums
  **92** and albums missing a track **74**. A tile that can only read 0 is worse than no tile.

  Two more definitions worth knowing before touching either of the last two strips: a genre's
  **`one-artist` is NOT the listing's `artists` column** with a filter on it (that column counts whose
  MAIN genre it is — 74 of 140 genres are one artist's and no sort finds them), and an artist's
  **`lookalike-name` counts CANDIDATES rather than faults** — much of what the separator list finds is
  a real band name, so it is a review queue and says so. It matches `name_fold` with `LIKE`, never
  `name` with a regex: the raw column's ICU collation makes Postgres refuse both, and sqlite has no
  regex at all. The artists strip also asks **"new this MONTH"** where the others ask the week,
  because artists arrive far less often than files (41 over seven days against 53 over thirty).

  Two definitions carry the weight: `incomplete` is per DISC and **strictly greater** (74 albums number
  above their file count and are short a track; 4 number below, which is repeated numbering — a
  different fault, and calling it incomplete sends a reader hunting a file that was never missing), and
  `added-this-week` reads the FILE's mtime because a row's `created_at` is a fact about the database
  (after a rebuild it answered every album of every album).

- [`docs/library-audit.md`](docs/library-audit.md) — **`app:audit`**: 25 checks in four groups, one Markdown document, and a `--cron` mode that only
  speaks when the findings move. Measured against the real library — 74 albums missing a track, 14
  with no folder image, 113 lookalike artist names, and every tag-hygiene check reading **0**, which
  is the point of the rule below.

  Three things worth knowing before touching it. **The browse-stats rule does not transfer**: "a
  tile that can only read 0 is worse than no tile" is about six tiles competing for a strip, while
  an audit row costs one line and tells a stranger with a badly tagged library that the check ran —
  so every check ships, clean ones collapse to a row, and only a check with findings gets a
  section. A check that could not run says **why** rather than showing a zero, because "0" from a
  check that never looked reads exactly like a healthy library. And **one detection can have two
  diagnoses**: colliding `(disc, track)` pairs inside one folder are duplicate numbering, across
  two they are two albums wearing one ALBUM tag — same query, different cure, and reported without
  the split it is eight rows for one problem.

  **NEVER PARSE A FOLDER NAME FOR MEANING** (a directory string is a grouping key; looking for
  `[Disc n]` gave three false positives out of four, because one collection spells its disc folders
  three ways), **mono is `channel = 'mono'`** and never `<> 'stereo'` (MP3 stores `joint_stereo`,
  so the loose form reads 5,708 faults on a library with none), and **`--quiet` is not available to
  any command** — Symfony defines `-q|--quiet` globally and registering it again throws.

- [`docs/scrobbling.md`](docs/scrobbling.md) — counting a PHONE's listens: a scrobbler app (Pano
  Scrobbler, beside any player — the guide shows Poweramp) reports to a **ListenBrainz-compatible
  endpoint** at `/api/listenbrainz` — the one machine-facing API, the exception to "no REST API",
  stateless in the `api` group. A device token (`mtsc_…`, sha256 stored, shown ONCE, ten per
  account) is minted and disconnected on `/dashboard/scrobbling`; the in-app guide
  (`/dashboard/scrobbling/guide`) has screenshots per language in `resources/app/assets/scrobbling/`.
  **Only a listen that matches a library file is stored** (`ListenMatcher`: folded title + artist,
  or title + album + length; never fuzzy) — anything else is counted on the token and dropped, and
  the guide says so up front. A retry is one listen (same file, same second, same reader). The read
  endpoints answer for the token's OWNER only, with one identical 404 for every other name. Pano's
  JSON reader rejects a listen missing ANY declared key, nulls included. **Pano's Charts screen**
  (`stats/user/{name}/artists|releases|recordings|listening-activity`) reads the YEAR PAGE'S OWN
  rankings (`ListeningRankings`) over a ListenBrainz `range` on the instance's calendar
  (`ListenBrainzRange`, `ListeningStats`); the activity is the PICKED period alone, never
  ListenBrainz's previous-plus-current pair, because Pano draws every bar in one row. Any error from
  a custom server — a 404 included — shows Pano's "this API may not be supported". `submit-listens` is in
  the WAF's body-not-inspected rule 10001: a big offline-cache flush passes 1,000 JSON arguments.
- [`docs/passkeys.md`](docs/passkeys.md) — passkeys: autofill on the name field plus a button, sharing
  ONE challenge. **Both buttons (login AND dashboard add) reach the browser's dialog with NOTHING
  awaited** — the challenge is prefetched on mount and held as a plain value (Safari refuses a
  ceremony a round trip separates from the click, with the same `NotAllowedError` as a closed dialog,
  so the failure is SILENT); Vitest pins it by asserting the ceremony was called before `add()` /
  `signIn()` first yields. Each registration fetch REPLACES the session's challenge, so never fetch
  two at once. **Autofill never arms while the button's ceremony runs** (a late one aborts the dialog).
  **Every new passkey is MAILED** (`PasskeyAddedNotification`): a passkey outlives a password change
  and skips 2FA, so it must never be added unnoticed.
  Adding/removing answer **423** until the password is confirmed; the section asks and re-runs the
  same action. The **Signal API** keeps password managers in step — `allAcceptedCredentials` ONLY from
  the reload after a removal (stale props would hide a working passkey). PHPUnit signs with a real key
  (`Tests\Support\SoftwareAuthenticator`); Playwright runs on `localhost` (WebAuthn refuses an IP), and
  Chromium's virtual authenticator answers AUTOFILL by itself — take autofill away to test the button.
- [`docs/playlists.md`](docs/playlists.md) — editing a playlist TOGETHER: an owner names
  collaborators (by username, on the edit page — never the prefetched detail page), who may do
  **everything but delete** (`AuthorizesPlaylistAccess` everywhere, `AuthorizesPlaylistOwnership`
  on delete alone: 404 for a stranger, 403 for a collaborator). **`Playlist::editableBy` is the one
  definition of "may edit"** — the shared `playlists` prop (`PlaylistOptions`, own first, shared
  ones carrying `owner`), `addablePlaylists`, search, and the share mint all ask it; a reader of
  "my playlists" that still says `where('user_id', …)` is a collaborator meeting a playlist in one
  place and being refused it in another. Every playlist SAYS whose it is ("owned by you" /
  "shared by Ash"). **Removing or leaving deletes that person's share links to the playlist** —
  the owner cannot see or revoke them otherwise. A rename's `unique` scopes to the OWNER'S
  `user_id`, and its clash message names the owner.
- [`docs/mixes.md`](docs/mixes.md) — MIXES (DE "Mixe"): a saved rule set plus an order and a size,
  **resolved on every request, never stored as tracks**. `App\Enums\MixRule` is the registry (a case
  is the key it is stored under in `mixes.rules`, `apply()` its only definition): genres and artists are
  each an EITHER-OF, artists go through `ArtistCredits`, the year is the RECORD'S, and stars and plays
  are the OWNER'S — a guest with a link has none. `App\Enums\MixSort` holds the orders, and every SQL
  order ends on `tracks.id`, or the `LIMIT` behind it changes WHICH songs a mix holds.
  **`App\Services\Mixes\MixTracks` is the one resolver** — the page, the listing's count, the export
  and, through `ShareGrant`, both media routes behind a link. Anything new that shows a mix asks it.
  **`mixes.rules` holds artist and genre ids with no foreign key**, so the scan rewrites them when
  a rename empties a row (`LibraryScanService::relinkMixRule`, by the share link's rule) — anything
  else that stores a taxonomy id in JSON needs the same, or it silently matches nothing.
  The share space alone asks `MixTracks::cachedFor` (a minute's cache keyed on rules, sort, size,
  seed and `updated_at`, because every cover and stream re-asks); the owner's side asks `for`, so a
  star just given shows at once.
  A random mix ranks each song by an **xxh3 of (seed, id)** in PHP rather than shuffling, so a new file
  slots in instead of turning the whole mix over; only "draw again" (a new seed) moves it, and a share
  link follows the redraw. Owner-only on every route, 404 for anyone else (`AuthorizesMixOwnership`);
  no collaborators, no search kind. The form's genre and artist pickers post HIDDEN INPUTS
  (`rules[genres][]`), because Inertia's `<Form>` serialises the DOM and a custom select is not a control.
- [`docs/ratings.md`](docs/ratings.md) — star ratings for a song, an album or an audiobook: one row
  per listener per subject (two nullable FKs + a CHECK, the `shares` shape), the average over
  EVERYBODY with its count beside it, and no zero (clearing is the DELETE). **`App\Services\Ratings\Ratings`
  owns the three facts** (`mine`, `average`, `count`) for every page, Now Playing and the write's
  answer. `useRating` debounces writes, sends ONE AT A TIME (parallel PUTs can commit out of
  order), draws an answer only while no newer choice exists, resets on a new SUBJECT only, and
  adopts a changed summary for the same subject only while nothing is pending. **Back** reads a
  per-reader in-memory answer as well as `router.remember`: Inertia pushes the next entry before
  swapping the page out, so an answer landing in that gap cannot be remembered — the
  `ratings.spec` Back test caught it once in a full parallel run. **Inertia v3 keeps an
  unchanged TOP-LEVEL prop's identity** (`preserveEqualProps`), so a watcher on one never fires
  for a mere re-send — but a prop NESTED in a larger one (Now Playing's `facts[id].rating`) is a
  new object whenever its parent changes, so compare those by value.
- [`docs/search.md`](docs/search.md) — search: one engine, a
  header overlay and a field on the Music page, and no per-widget boxes. The rule everything turns on
  is that **a row matches its OWN name** — measured: "black" is 77 songs by title against 1,238 once
  artist/album/genre count, a tenth of the library — so the wide search stays where it already lives,
  in the listings, reached by "see all in Songs" (`?search=`). Also: fixed groups rather than
  cross-kind scoring, four ranking tiers with a **total** tie-break (`LIMIT 5` over a partial order
  flickers), a JSON endpoint because a typeahead must not re-render the page (the prefetch rule), and
  the one migration it needed — `playlists` was left out of the `name_fold` set.

  **The kinds are a REGISTRY, not a union** — `App\Enums\SearchKind` (whose `cases()` **is** the group
  order, so `?kinds=` narrows without reordering) plus one class per kind in
  `app/Services/Search/Kinds/`, over a shared `DatabaseKind` where the own-name rule physically
  lives: whatever a kind names in `matched()` is all it can be found by. Audiobooks are one such entry
  (`AudiobookKind`, one case, one registry line). **Anything new here adds an entry rather
  than a branch.**

  Three things worth knowing before touching it. `useLibrarySearch` is **per-instance, not a module
  singleton** like every other composable here — the overlay and the Music page are two boxes that
  may legitimately hold different questions — and its abort plus an identity check on the way back in
  are what stop a slow answer for "bla" painting over "black". The overlay **registers itself**
  (`noteSearchOverlay`), which is how the header's trigger and the `/` / ⌘K keys stay absent in the
  guest share space, exactly as the play queue's panel and toggle do. And the second line of a row
  travels as a **number or a name, never a phrase** — `"12 Alben"` composed in PHP would be German on
  a page read in English.
- [`docs/sharing.md`](docs/sharing.md) — share links: play one song / album / artist / audiobook / playlist / mix with
  **no account**. Why a `shares` row rather than a signed URL (a signature is an assertion, not a
  record, so nothing can revoke it), the one-FK-per-kind subject and its CHECK, and the
  `/s/{share}` space whose containment is **structural** — a share cannot name a track outside its
  grant, so `/music` stays wholly behind `auth`. Records the two seams the code already had:
  `PlaylistSubject::apply()`, so a share grants the same tracks "play this" does (the artist trap — see
  *An ARTIST is credited two ways* above), and the queue's per-track `streamUrl` override, which means
  the player needs no change at all.

  **One class owns the grant** — `App\Services\Shares\ShareGrant`. The guest page is drawn from
  `tracks()` and both media routes admit a track through `contains()`, over the same `query()`;
  written twice they drift, and the drift reads as a player stopping silently on one song out of
  ninety. **Anything new under `/s/` asks it rather than re-deriving the set.**

  **A PLAYLIST is the exception to both of those sentences.** Its tracks are
  `playlist_tracks` rows in the reader's own `position` order, so `ShareSubject::grant()` answers
  **null** for it and `ShareGrant` joins the pivot — and `ShareGrant::entries()` must sort on that
  position, because `QueuePayload::fromQuery`'s album-then-disc-then-track order would silently
  rewrite a hand-made list. Nothing is snapshotted: the grant is resolved per request, so a shared
  playlist follows its owner's edits on the guest's next reload (the owner's requirement) and a
  removed track stops streaming at once. It is also the **only subject with an owner** — the mint
  request narrows its `exists` rule by `user_id`, a 422 rather than a 403, so refusing does not
  confirm the playlist exists.

  **`/dashboard/shared` sends TWO lists** — `shares` and `expiredShares`, sorted in
  opposite directions, with no `expired` flag on the row because the list it arrives in is that
  answer. **The word "abgelaufen" on a dead row is a button**: `PATCH /shares/{share}/renew` gives
  it another seven days, which is what makes the thirty-day grace period worth having (the same URL
  a reader already sent starts working again). **A LIVE link cannot be renewed** — that would be the
  extension `store`'s re-hand rule exists to prevent — and both refusals answer 404.

  **No genre shares, ever** (a genre is a shelf, not a thing somebody chose to send) — stated in
  `App\Enums\ShareSubject`, which simply has no case for one, so none can be minted by a
  hand-written request. A whole audiobook IS shareable (`ShareSubject::Audiobook`, pinned in
  `tests/Feature/Shares/AudiobookShareTest.php`).

  Two things about the guest page worth knowing before touching the player: it renders in
  **`ShareLayout`** (FullLayout minus the breadcrumb, minus persistence), and that second half is why
  `usePlayerQueue` has an **ephemeral mode** — a signed-in owner opening their own link must not have
  their real queue overwritten with `/s/…` URLs that die in seven days.
