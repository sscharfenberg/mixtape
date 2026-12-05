# Ratings — stars for a song, an album, an audiobook

Every signed-in listener can give a song, an album or an audiobook one to five stars, change them,
and take them back. Everybody sees the average, and each reader sees, and can change, their own stars.
The control sits in the hero of each of the three detail pages and on Now Playing for the song
that is playing.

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

## Writing

`PUT` gives stars and `DELETE` takes them back. Both are JSON through `useHttp`, never an Inertia
visit. A press changes three numbers, and a visit would re-render the whole detail page to deliver
them. Both answer the fresh summary, which replaces the client's, so other listeners' latest stars
appear with the reader's own. Each verb has its own throttle bucket of 60 a minute.

There is **no zero stars**. Clearing is the DELETE, behind its own button, which appears only when
there is something to clear. "Unrated" must never be confused with "rated badly" in the average.

`useRating` owns the client state, under six rules:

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
    landing mid-navigation is what a loaded machine produces). It is used only when the page comes
    back with a summary the tab had already shown before that answer, so a genuinely fresh prop
    from a later visit wins; and it is keyed by the reader, because the persistent layout — and
    the module — outlive a logout.

  After a full reload both are empty, and the server's prop is the fresher anyway.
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
