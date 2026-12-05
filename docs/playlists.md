# Playlists — editing together

A playlist is one listener's own running order across the collection. It can mix music with
audiobook chapters, it is ordered by hand, and it is private to its owner. The owner may name
**collaborators**: other accounts that may edit it with them. This document is about that second
half. The tables are in [`data-model.md`](data-model.md) → *Saved playlists*, and sharing a playlist
with a guest is in [`sharing.md`](sharing.md).

Read alongside:

- [`sharing.md`](sharing.md) — the `/s/` link, which hands a playlist to somebody with no account. A
  collaborator is the opposite case: somebody with an account who may change the playlist.
- [`architecture.md`](architecture.md) → *Frontend conventions* — the page and component rules the
  listing and the edit page follow.

## Editing together

### What a collaborator may do

**Everything but delete.** A collaborator may:

- open the playlist;
- rename it and change its blurb;
- add, reorder and remove tracks, and sort them by path;
- export it;
- share it with a guest;
- name further collaborators.

Deleting stays with the owner, because it takes the list away from every collaborator and revokes
every link any of them sent.

A playlist therefore has two kinds of guard, as two traits in `app/Http/Requests/Playlists/Concerns/`:

| Guard | Asks | Used by | Refusal |
| --- | --- | --- | --- |
| `AuthorizesPlaylistAccess` | owner **or** collaborator | every playlist request but delete | 404 |
| `AuthorizesPlaylistOwnership` | owner | `DeletePlaylistRequest` | 404 for a stranger, **403 for a collaborator** |

A stranger gets a 404 wherever a 403 would confirm that a guessed id names somebody's playlist. A
collaborator already has the playlist open, so for them its existence is no secret, and the honest
answer is that deleting it is the owner's job.

### One definition of "may edit"

**`Playlist::editableBy($user)` is the definition, and every reader of "my playlists" asks it.**
A collaborator who can find a playlist in one place but is refused it in another is the failure
this design prevents. The readers are:

- the authorization trait (`Playlist::isEditableBy`, the per-row form);
- the shared `playlists` prop that every "add to playlist" select picks from (`PlaylistOptions`);
- a detail page's `addablePlaylists` (`PlaylistAdditions::openTo`);
- the search's playlist kind;
- the share mint's `exists` rule (`Playlist::constrainToEditor`, the same condition for a plain query
  builder).

It is a correlated `EXISTS` on the pivot rather than a join, so a playlist with three collaborators
is still one row. `tests/Feature/Playlists/PlaylistCollaboratorsTest.php` asks each of those readers
in turn.

### Whose a playlist is is always said

Every playlist says in words whose it is, on the listing and on its own page: **"owned by you"** on
the reader's own, and **"shared by Ash"** on one somebody else lets them edit. Marking the reader's
own ones too makes the badge a fact read off each entry, rather than an exception a reader has to
notice by its absence. The `PlaylistAccess` service shapes it for the two pages that receive it.

- **The listing has two lists.** The reader's own come first, in the order they dragged them into.
  The ones shared with them follow under "Shared with you", sorted by name and with no grip: a shared
  playlist's `position` is its owner's arrangement of the owner's lists, which means nothing to
  anybody else. "Export all" covers the reader's own; a shared playlist exports from its own row.
  The page receives them as `ownPlaylists` and `sharedPlaylists` — **never `playlists`**, which is
  the shared offer below: a page's props are merged over the shared ones, so a page prop of that
  name would silently replace the offer on exactly this page.
- **The add-to-playlist selects** list the reader's own first, then the shared ones, each labelled
  with its owner ("Rock (by Ash)"). Names are unique per owner only, so without the label a reader
  who keeps a "Rock" and helps with a friend's "Rock" would see two identical lines.
- **The detail page** leads its facts with the ownership tile, counts the people who edit the
  playlist with its owner, and offers "delete" to the owner only.

### The people, on the edit page

The list of people and the "add a person" form are on the playlist's **edit page**, not its detail
page. They are a form, the detail page is prefetched from the listing, and a prefetched page loses
what is typed into its forms (the rule in `CLAUDE.md`). The detail page's hero links there
("edit metadata", after "share"), as does the listing row's menu — neither link prefetches, for the
same reason.

- **Any editor may add a person**, by their **username**. That is the login name: the one identifier
  everybody on a family instance already knows of everybody else. An e-mail address is private, and
  an id is meaningless to a person. The form refuses, each with its own sentence:
  - a name that matches no account;
  - the owner, who is never a collaborator row;
  - somebody already on the list.

  So the form tells a signed-in reader whether a username exists. On an invite-only instance whose
  readers are the owner's family and friends, that is the feature working, and nothing is reachable
  without an account.
- **The owner may remove anybody; a collaborator may only leave.** Adding is open because it gives.
  Removing takes a playlist away from somebody, and among collaborators that would let one of them
  shut the others out of a list that is the owner's to share. When a collaborator presses "remove"
  beside somebody else, the answer is a 403, because the page listed that person and the refusal
  discloses nothing. Somebody who leaves lands on the listing, because the edit page they pressed it
  on is no longer theirs.

### A removed collaborator's links go with them

**Removing or leaving deletes every share link that person minted for the playlist**, in the same
transaction as the pivot row. A share is resolved per request, so without this a link a former
collaborator sent would keep playing the playlist after the owner had taken them off. The owner
could neither see that link nor revoke it, because a share is listed only on the minter's own
dashboard. Their links to anything else are untouched. The tooltips on "remove" and "leave" say
this, because the button itself cannot.

### A rename clashes with the owner's names

`UNIQUE (user_id, name)` is per owner, and a collaborator's rename is a rename among the **owner's**
lists. So the `unique` rule scopes to the edited playlist's `user_id`, not the caller's. A clash
names the owner ("Ash already has a playlist with this name"), because "you already have one"
would be false. `ValidatesPlaylistMetadata::messagesFor` is the one place that sentence is chosen,
and the controller's answer to a lost unique race reads it too.

### Two editors at once

Adding tracks reads the playlist's contents and its last position, then writes after them. With two
editors that read-then-write can interleave, so `PlaylistAdditions::append` takes a row lock on the
playlist first (`lockForUpdate` on the row, not on the `max(position)` read, which Postgres refuses).
The second writer waits for the first to commit, then sees its rows.

**Every write to the running order takes that same lock**, because `position` stays contiguous only
if each write works from the numbers as they stand at the moment it writes:

- **A removal** re-reads the entry's position under the lock and closes the gap from there. The copy
  route binding loaded can be stale, and a decrement from a stale number leaves a gap or two rows on
  one position. An entry somebody else removed first closes nothing.
- **A reorder** sends the whole running order, and validation refuses it (422) when it is already
  stale — an entry named that has gone, or one missing that has arrived: reloading shows the
  playlist as it now is. Checking the order is one read of the playlist's entries, however long it
  is. A change that lands between that check and the write is absorbed rather than refused: under
  the lock the order is laid over the entries that exist now, and anything added meanwhile follows
  it in the place it already held.

### Deliberately absent

- **No permission levels.** A collaborator is a full editor short of delete. A read-only member
  would be a guest link with an account attached, and the `/s/` link already covers reading.
- **No transfer of ownership.** The owner is `playlists.user_id`, and a playlist leaves its owner
  only by being deleted.
- **No notification** when somebody is added. The playlist appears in their listing under "Shared
  with you", and they hear about it from the person who added them.
- **No per-reader order for shared playlists.** Arranging somebody else's playlists among one's own
  would need an ordering that belongs to the reader rather than to the playlist, for a list most
  readers never have.
