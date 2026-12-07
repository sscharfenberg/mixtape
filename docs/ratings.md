# Ratings — stars for a song, an album, an audiobook

Every signed-in listener can give a song, an album or an audiobook one to five stars, change them,
and take them back. Everybody sees the average, and each reader sees, and can change, their own stars.
The control sits in the hero of each of the three detail pages, on Now Playing for the song
that is playing, and in a column of every songs and albums table; album and book tiles show the
reader's own stars read-only.

Read alongside:

- [`now-playing.md`](now-playing.md) — the page whose `facts` round trip carries the playing
  song's stars.
- [`architecture.md`](architecture.md) → *Frontend conventions* — the hero and its fact tiles the
  control is drawn among.

## What can be rated, and what cannot

`App\Enums\RatingSubject` is the whole list: **song**, **album**, **audiobook**. The URL names the
kind (`/ratings/{song|album|audiobook}/{id}`), and the request checks the row against it, not
just its existence. Albums and audiobooks share `collections`, and songs and chapters share
`tracks`, so without the kind check an audiobook's id could be rated through `album`. A
mismatch, or an id that names nothing, answers 404.

Deliberately absent:

- **A chapter.** A chapter of a 673-part book is a slice of one work, and the book is what a
  listener has an opinion about. On Now Playing a chapter therefore has no stars (`rating: null`).
- **An artist or a genre.** An artist's standing is what their songs and albums earn, and a genre
  is a shelf, not something a person made.
- **A playlist.** It is somebody's own list; stars on it would rate the person.

An album's stars are the record's own, **not** the average of its songs' stars. A listener who loves
one track of an album and skips the rest rates the two differently, and both readings are kept.

## The shape

One table, `ratings`: a listener, **two nullable foreign keys** (`track_id` for a song,
`collection_id` for an album or audiobook), and `stars`. The table is the same shape as `shares`.
On Postgres a CHECK requires exactly one subject column to be set and the stars to be between 1
and 5. They are real foreign keys rather than a polymorphic pair, so a rescan that drops a file or
an album cascades its ratings away instead of leaving stars that point at nothing. Deleting an
account removes its ratings too.

**A re-tag does not lose them.** The scan keeps a track's id through a same-path re-tag, so a
song's stars stay put; and a corrected album or book title — which files the tracks under a new
collection and empties the old one — hands that collection's ratings to the new one before the
prune ([`data-model.md`](data-model.md) → the scan's steps). A deleted file's stars move to a
surviving clone when there is one.

**One row per listener per subject**, enforced by two unique indexes that lead with `user_id`.
Writes are an upsert against them, so two presses racing on a slow connection end as one row
holding whichever arrived last, never as a unique-violation 500. NULLs are distinct in a unique
index on both engines, so a listener's song row and album row never collide on the column each
leaves empty.

## What a page is sent

The answer is always three raw facts (`App\Services\Ratings\Ratings`). It is the same on a
detail page, on Now Playing and in the answer to a write:

| Field | Meaning |
| --- | --- |
| `mine` | The reader's own stars, or null. |
| `average` | The mean over **every** listener who rated it, the reader included. Unrounded; null when nobody has. |
| `count` | How many listeners that average covers. |

**The count travels with the average** because this is a family instance. An average of one
listener is just that listener's opinion, and the count is what lets a reader tell "4,0 from one
person" from "4,0 from nine". The client formats the average to one padded decimal in the reader's
locale (`formatAverageRating`), so "4,0" sits beside "3,7" as the same kind of number.

**The zero rule** matches the play counts: with no ratings at all the average tile is not drawn,
so a fresh library does not show "Ø –" on every page. The reader's own tile is always drawn,
because it is the way in.

On the detail pages `rating` is a **closure** prop, so the partial reloads those pages make for
`plays` and `queueTracks` do not pay for its two queries.

## On a listing

Every songs table (the Songs listing, an album's tracks, an artist's and a genre's songs tab) and
the Albums listing carry a **rating** column: the reader's own stars, drawn as their own
`StarRating` (`RatingCell`) and changeable right in the row. The album and book tiles
(`Discography` — an artist's and a genre's albums tab, the three Audiobooks tabs) draw the same
stars **read-only** (`RatingReadout`), because a tile is one link and a control inside an anchor is
invalid HTML; changing them is a hop to the subject's page — and on Back, the tile draws the stars
given there (`useKeptStars`, under the same rule as *Back draws the stars just given* below).

- **The reader's own, never the average.** The row's stars are a control, and only one's own can
  be changed. The average lives on the subject's page with its count beside it; a column of
  averages would show "4,0" from one listener with nothing to say so.
- **A song row is the song's.** On an album's page the hero rates the record and the column its
  tracks — the two are different opinions (see *What can be rated*).
- **`Ratings::withOwnStars` is the one reader.** It joins the reader's row (at most one per
  subject, by the unique indexes, so a listing's rows cannot multiply) and selects `own_stars`
  for the row and `own_stars_sort` for the sort. The join is a narrowed subquery naming only
  `subject_id` and `stars`, because a listing's filters spell some columns unqualified and the
  bare table would bring an `id` and a `created_at` to collide with them.
- **It sorts, unrated below one star.** The sort column folds "none" to 0, so ascending puts the
  unrated first and descending last, the same on Postgres and SQLite — the raw nullable column
  would sort unrated rows to opposite ends on the two engines.
- **A row sends one number**, not the three facts. `RatingCell` starts `useRating` from it with no
  average; the write's answer brings the real summary, of which the cell draws only `mine`.
- **On a phone, an unrated row has no rating field.** The DataTable's card layout drops a field
  with no value, as it does for every column; a song is rated there from its own page.

## Writing

`PUT` gives stars and `DELETE` takes them back. Both are JSON through `useHttp`, never an Inertia
visit. A press changes three numbers, and a visit would re-render the whole detail page to deliver
them. Both answer the fresh summary, which replaces the client's, so other listeners' latest stars
appear with the reader's own. Each verb has its own throttle bucket of 60 a minute.

There is **no zero stars**. Clearing is the DELETE, behind its own button, which appears only when
there is something to clear. "Unrated" must never be confused with "rated badly" in the average.

`useRating` owns the client state, under seven rules:

- **The stars move at once; the write waits** for them to settle (`RATING_WRITE_DELAY_MS`). A
  keyboard sweep from one star to five is one write, not five, and holding an arrow key down
  cannot run into the throttle. The delayed write carries the stars chosen, not whatever is drawn
  when its timer fires.
- **One write at a time.** A choice that settles while a write is travelling waits for its answer
  and then goes out; a second choice waiting beside it replaces the first. Two writes in flight
  would reach php-fpm in parallel and could commit in either order — the stars drawn and the row
  stored disagreeing until the next reload.
- **An answer is drawn only while it is the newest word on the stars** — not while a later choice
  waits out its delay or queues behind it. It still counts as what the server last confirmed. A
  failed write, including a 422 (which `useHttp` resolves with nothing rather than throwing),
  restores that summary and shows a toast.
- **Only a new subject resets it.** The same subject's summary arrives again without the reader
  moving on: a DataTable visit re-sends every prop, and Now Playing rebuilds its `facts` map
  whenever one of its tracks changes. The summary is compared by value, because Inertia keeps the
  identity of an unchanged top-level prop but not of one nested in a larger prop. A summary that
  really changed (another listener rated in between) is adopted only while no choice is waiting,
  queued or travelling, because the reader's newer choice is what that write is about to make true.
- **Back draws the stars just given**, though Back restores a page with the props it first arrived
  with. Two stores carry the answer across, and the freshest that applies wins on mount:
  - the **history entry** (`router.remember`), which survives a reload of a later page — written
    only while the address bar still shows the page Inertia has on screen, because Inertia pushes
    the next entry BEFORE it swaps the page out, and a remember in that gap would land on the wrong
    entry;
  - an **in-memory answer per reader and subject**, which covers exactly that gap (an answer
    landing mid-navigation is what a loaded machine produces) and the page returned to not being
    the page rated on — a listing row or a tile whose stars were changed on the album's page. It is
    used only when the page comes back with a summary the tab had already shown before that
    answer, so a genuinely fresh prop from a later visit wins. "Shown" is recorded for the whole
    tab, by every control and tile, because those summaries differ in shape: a row or a tile knows
    only the reader's stars (`ownRating`), the album's page the whole summary. It is keyed by the
    reader, because the persistent layout — and the module — outlive a logout.

  After a full reload both are empty, and the server's prop is the fresher anyway.
- **Two controls for one subject follow each other.** A DataTable draws every cell twice — the
  table, and the cards the other screen width shows — so a row's stars are two mounted controls,
  one of them hidden. Each adopts an answer the other drew (the kept answers are reactive), unless
  it has a choice of its own waiting, queued or travelling; otherwise resizing across the
  breakpoint after rating would show the stars from before. Answers are ordered by when their
  write was **sent**, so a slow answer from one control never replaces a newer one from the other,
  and a control moving onto a new subject judges that subject's kept answer on arrival rather
  than adopting it.
- **Leaving is not taking the stars back.** A write still waiting when the component unmounts,
  or when the props move to a different subject, is sent for the subject it was chosen on — at
  once, or behind the write already travelling. Its answer is not drawn over whatever is showing
  now.

## The control

`StarRating` is a **radio group**: five `role="radio"` buttons inside a `role="radiogroup"`, so a
screen reader announces "3 Sterne, Optionsfeld, ausgewählt, 3 von 5". The keyboard works the way it
does in any radio group. The group has one tab stop (the chosen star, or the first if none is
chosen), the arrow keys move and choose, and Home and End jump to the ends. Five separate tab stops
would cost five key presses to get past a control most readers never touch. When a pointer hovers a
star, that star and every star before it light up, so the reader sees the result before committing.
