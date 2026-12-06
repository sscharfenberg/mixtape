# Mixes — playlists that fill themselves

A mix is a saved set of rules ("Britpop or Trip Hop, from records of 1990 or later, that I haven't
played in 30 days") plus an order and a size. Its songs are not stored anywhere: every page, export
and share link that shows a mix resolves its rules against the library as it is (a share link give
or take a minute, below), so a mix keeps pace with new files, new stars and new listening without
anybody touching it.

Mixes live on the Playlists page, as a third list beside the reader's own playlists and the ones
shared with them, and each has a page shaped like a playlist's (`/mixes/{id}`).

Read alongside:

- [`playlists.md`](playlists.md) — the hand-made lists a mix sits beside, and whose page, rows and
  export dialog it reuses.
- [`sharing.md`](sharing.md) — the `/s/` space a mix can be sent through.
- [`ratings.md`](ratings.md) and [`player.md`](player.md) → *listening history* — the stars and
  plays two of the rules read.

## What a mix is

```
mixes
  id            uuid pk
  user_id       uuid fk → users  (cascade)
  name          string(255)
  description   text nullable
  rules         json             # only the rules that are set — see below
  sort          string(16)       # App\Enums\MixSort
  size          smallint         # at most this many songs, 1–500
  seed          int              # the random draw; changed only by "draw again"
  timestamps
  UNIQUE (user_id, name)
```

`rules` is an object keyed by rule (`{"genres": ["…"], "yearFrom": 1990}`), holding only the rules
the owner set. A rule that is absent is no rule at all, and a mix with no rules is the whole music
library cut to its size — "fifty songs at random" is a legitimate mix.

**JSON rather than a column per rule**, because the rule set is a registry that grows: a new rule is
an enum case, a translation and a form field, never a migration. The validation is what keeps the
JSON honest — `rules` is `array:<the registry's keys>`, so an unknown key is refused rather than
stored and ignored.

## The rules

`App\Enums\MixRule` is the whole list, and its `apply()` is the only place a rule is defined. The
form, the validation and the resolver all walk `cases()`.

| rule | a song passes when |
| --- | --- |
| `genres` | its genre is any of these |
| `artists` | it is by any of these, **credited either way** (`ArtistCredits`) |
| `yearFrom` / `yearTo` | its **record's** year is at least / at most this |
| `minStars` | the owner gave it at least this many stars |
| `minPlays` | the owner played it at least this many times |
| `notPlayedDays` | the owner has not played it in this many days — **never played counts** |
| `addedDays` | its file arrived in the last this-many days (`tracks.modified_at`) |

A song must pass **every** rule the mix sets. The two list rules are each an **either-of**, because
a song has one genre: "Metal and Doom" as a conjunction would match nothing. The mix page says so in
words ("Genres: Metal, Doom, or Sludge"), formatted by `Intl.ListFormat` in the reader's language.

Three choices worth knowing:

- **Artists go through `ArtistCredits`**, the same union every other reader of "their songs" uses
  (CLAUDE.md → *An ARTIST is credited two ways*). A mix that took `tracks.artist_id` alone would
  miss a record credited to the band whose files tag a guest.
- **The year is the RECORD'S**, `collections.year`, the one every page prints — a compilation's
  songs are from the compilation's year, which is what a reader looking at the album page expects.
- **Stars and plays are the OWNER'S, always**, never the reader's. The only other reader a mix has
  is a guest with a link, and what that link shares is the owner's mix — a guest has no stars to
  read anyway.

**Music only.** The resolver narrows to `tracks.type = music` before any rule runs: a chapter of an
audiobook is a slice of one work, not a song to mix.

**A list rule names at most fifty ids** (`MixRule::MAX_LIST`). A mix is a choice, not a catalogue,
and the cap bounds the `whereIn` the rule becomes.

**A rename carries the rule along.** A genre or artist is keyed on its name, so a re-tag beyond a
change of case files the songs under a new row and the scan prunes the old one. Before the prune,
the scan rewrites every list rule naming the emptied row to name the row its tracks went to — in
place, without repeating an id the rule already holds, and without moving the mix's `updated_at`
(`LibraryScanService::relinkMixRule`). The test is the share link's: only when ALL of them went to
ONE row, and for an artist asked per credit, as `sharing.md` → *A re-tag is not a drop* explains.

**An id that no longer exists matches nothing**, which is the honest reading of a genre a rescan
removed, or of one split in two by a re-tag. The edit form leaves such ids out of what it offers
back, and the mix page names only the ones that still resolve, so a stale uuid never reaches a
reader as text.

### The form

Each list rule is a **select that adds** over a row of chips, rather than a multi-select listbox:
the artist list is hundreds of names, and the app's `Select` already types ahead over a long list.
The chips post as hidden inputs (`rules[genres][]`), because Inertia's `<Form>` serialises the DOM at
submit and a custom select is not a form control. The form remembers its fields with `useRemember`,
for the reason CLAUDE.md gives under *never prefetch a link to a form*.

## Order and size

`App\Enums\MixSort` decides which songs a mix keeps as much as where they sit, because the size cuts
the ordered list: "the 50 newest" and "50 at random" are different songs.

| sort | order |
| --- | --- |
| `random` | a stable draw — below |
| `newest` | newest file first |
| `most-played` | the owner's most played first |
| `album` | record by record: newest record first, then disc and track |

**Every SQL order ends on `tracks.id`.** With a `LIMIT` behind it, a partial order would change
WHICH songs a mix holds between two loads, not just where they sit.

### A random draw that holds still

A random mix shows the same songs in the same order on every visit until the owner presses **Draw
again**, which stores a new `seed` — and leaves `updated_at` alone, because the page's "updated" fact
dates the mix's definition and a redraw changes none of it. Each candidate's place is a hash of the seed and its id
(`MixSort::rank`, xxh3), and the mix keeps the lowest `size` of them.

**A per-song hash rather than a shuffled list**, because of what happens when the library changes. A
shuffle is a different permutation the moment one song joins or one rating changes, so the whole mix
would turn over for one new file. With a hash every song has a place of its own: a newcomer slots in
at its place, pushes the last one out, and leaves the rest where they were. `MixTracksTest` pins
exactly that.

**In PHP rather than SQL**, because neither Postgres nor sqlite has a seeded random of its own and the
two share no hash function. The cost is plucking every candidate's id — one column — and hashing it,
on each resolve; the cache below keeps that off the path of every request a share link makes.

## Resolved on every request

`App\Services\Mixes\MixTracks` is the **one** place rules, order and size become songs. Everything
that shows a mix asks it: the mix page, the listing's count, the export, and — through `ShareGrant` —
the guest page and both media routes behind a link. Written twice, "the mix" would drift between the
page and the stream, and the drift reads as a guest's player stopping silently on one song.

Its answer is an **ordered list of ids**, resolved once per instance and reused for every question
asked of it (the rows, the facts, whether a track is in the mix). Ids are the one representation both
kinds of order share, since a random order is decided in PHP.

**Behind a share link, the list is cached for a minute** (`MixTracks::cachedFor`,
`MixTracks::CACHE_SECONDS`, the app's cache store), across instances and requests. The owner's page,
the listing's count and the export resolve afresh (`MixTracks::for`): they are asked once per visit,
and a star just given has to land in a stars rule's mix the moment the owner looks. A guest scrolling a long shared mix sets off a cover request per row and a
stream request per song, every one of which asks `ShareGrant::contains`, and without the cache each
of those re-ranked the library. The key is the mix's id plus a hash of its rules, sort, size, seed
and `updated_at` — the rules and seed themselves rather than the timestamp alone, because "Draw
again" leaves `updated_at` alone and timestamps store whole seconds.

What "resolved, not stored" means in practice:

- **An edit shows at once** — on the page the save lands on, in the next export, and on a guest's
  next reload of a link already sent. It changes the key.
- **A shared link follows the mix**, a reshuffle included, at once for the same reason. The page's
  tooltip on "Draw again" says so, because it is the one thing about the button a reader would not
  guess.
- **Behind a share link, a change outside the mix arrives within a minute.** A new file, a new star
  or a play that one of the rules reads is not in the key, so it waits out the cached list; the
  owner's own page sees it at once. That is the trade for not
  re-ranking the library per request, and `MixTracksTest` pins it at a minute.
- **A guest page resolves it once.** That page asks through five services (the page, the hero's
  artwork and sleeves, the card's picture and summary), and `ShareGrant::for` keeps one grant per
  Share instance, so they share one `MixTracks`. The media requests that follow read the cached
  list.
- **The listing's count is per mix**: `min(candidates, size)`, one count query each. A reader with a
  handful of mixes costs a handful of counts; nothing on the listing resolves the songs themselves.

## One owner

A mix belongs to its owner alone: no collaborators, and nobody else's mixes anywhere in the UI.
Every route on `{mix}` — show, edit, update, draw again, export, delete — goes through
`AuthorizesMixOwnership`, which answers **404, never 403**: with nobody else able to know an id names
a mix, "you may not" would be the disclosure. A rename's `unique` is per owner.

**No collaborators, deliberately.** A playlist's contents are choices, so two people can share the
choosing. A mix's contents are the consequence of rules over the owner's own stars and plays, which
another editor could change but never see the effect of from their own listening.

## Sharing and exporting

**A mix is a share subject** (`ShareSubject::Mix`, `shares.mix_id`, cascading with the mix). Like a
playlist, it has an owner and an order no column on `tracks` expresses, so `ShareSubject::grant()`
answers `null` for it and `ShareGrant` asks `MixTracks` for both the set and its order. Only the
owner may mint one: the mint request narrows its `exists` rule to the owner's mixes, so a stranger's
id fails as a made-up one does (422, not 403). Deleting the mix deletes its links.

**The export** is the playlist's dialog and `PlaylistExport`'s renderer, fed the mix's songs in its
order. The listing offers no export for a mix: a mix exports from its own page, where its songs are
already in hand for the dialog. The dialog asks for the music prefix alone — a mix holds no
audiobook chapter, so the audiobook prefix a playlist's export takes has nothing to do here, and
the page sends no fallback for it.

## Tests, and which layer answers what

- **PHPUnit** answers which songs a rule set comes to (`MixTracksTest`: every rule, the owner-only
  reading of stars and plays, every order, the size cut, the stable draw, a newcomer slotting in, and
  what reaches through the cache when)
  and who reaches what (`MixPagesTest`: the form both ways, per-owner names, 404 on every route for a
  stranger, the export's bytes, and a share link playing only what the mix holds). The two
  route-table tests (`RateLimitBucketsTest`, `PrecognitionSideEffectsTest`) list the mix routes like
  every other. A rule following a rename is the scan's, and `LibraryScanServiceTest` pins it beside
  the share links it moves with.
- **Vitest** owns what PHP cannot see: the rules as sentences in either language (`MixRules.test.ts`),
  the picker's chips and hidden inputs (`MixPicker.test.ts`), and the mix entries on the listing.
- **Playwright** (`mixes.spec.ts`) takes the journey: the picker's ids actually reaching the server, an
  edit changing the songs on the page it lands on, a draw holding still across reloads, a guest
  hearing the owner's order, and a deleted mix's link answering 404.

## Deliberately absent

- **No collaborators** — see *One owner*.
- **No search kind.** A reader keeps a handful of mixes, all on the Playlists page by name. Should
  that stop being true, a kind is one `SearchKind` entry ([`search.md`](search.md)), not a branch.
- **No play counts on the mix page.** A mix's songs change under it, so "played n times from this
  mix" would describe a list that no longer exists.
- **No audiobook chapters**, and no rule that could add them — see *Music only* above.
