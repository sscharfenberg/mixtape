<?php

namespace App\Http\Requests\Playlists;

use App\Http\Requests\Playlists\Concerns\AuthorizesPlaylistAccess;
use App\Models\PlaylistTrack;
use App\Services\Playlists\PlaylistAdditions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * One playlist's entries in a new order (`PUT /playlists/{playlist}/tracks/order`).
 *
 * OWNERSHIP IS SPLIT ACROSS BOTH HALVES, which is the difference from
 * {@see ReorderPlaylistsRequest} and worth reading before copying either. There, the ids ARE
 * the playlists, so ownership is a per-id question and nothing needs authorizing. Here the
 * playlist comes from the URL and the ids are its entries, so the two questions are different:
 * "may you edit this playlist" is authorization (and answers 404, so a guessed uuid cannot
 * confirm the playlist exists), while "does this entry belong to that playlist" is validation —
 * a foreign entry id then fails on the field that carries it rather than 404-ing a request that
 * was otherwise fine.
 *
 * THE LIST MUST BE COMPLETE, for the reason the playlists version records: renumbering only
 * the ids sent would leave every unlisted entry on its old number, interleaved with the new
 * ones — an order the reader never asked for and cannot see the logic of. The UI always
 * sends the whole list, so requiring it costs nothing and turns a confusing half-write into
 * a 422.
 *
 * ONE QUERY ANSWERS BOTH, not one per id. The playlist's own entry ids are read once
 * ({@see entryIds}) and every sent id is looked up in that set in PHP — so a 673-chapter
 * playlist costs one indexed read rather than 673 `exists` probes, and no id from the body is
 * ever bound into SQL. The same read sets the bound on how many ids a body may carry.
 */
class ReorderPlaylistTracksRequest extends FormRequest
{
    use AuthorizesPlaylistAccess;

    /**
     * Stop at the first attribute that fails, so an over-long body is refused on `ids` alone.
     *
     * `ids` is validated before the `ids.*` it expands into, and without this every one of those
     * would still be checked after the length had already failed — the work the bound exists to
     * spare. Nothing is lost: the UI reads no field of this endpoint's errors, and each later
     * check only means anything once the earlier ones have passed.
     */
    protected $stopOnFirstFailure = true;

    /** @var list<string>|null the playlist's entry ids, memoised by {@see entryIds} */
    private ?array $entryIds = null;

    /**
     * The shape of the order: a non-empty list of distinct uuids, bounded in length.
     *
     * The bound is the larger of what one add may carry (PlaylistAdditions::MAX_TRACKS) and what
     * this playlist holds. Never below the playlist's own size, since nothing stops a playlist
     * growing past one add through several; never below the constant, so a stale order a few
     * ids longer than the playlist (a collaborator removed a row meanwhile) still reaches the
     * per-id check below and fails on the id that went, rather than on its length. What the
     * bound refuses is a body the size of the request limit, before any of its ids is examined.
     */
    public function rules(): array
    {
        $max = max(PlaylistAdditions::MAX_TRACKS, count($this->entryIds()));

        return [
            'ids' => ['required', 'array', 'min:1', 'max:'.$max],
            // The PIVOT rows' ids, not the tracks': one track may sit in a playlist twice, so
            // a track id does not identify a position. Membership in THIS playlist is checked
            // in `withValidator`, against one read of its entries.
            'ids.*' => ['required', 'uuid', 'distinct'],
        ];
    }

    /**
     * Reject an id that is not one of this playlist's entries, then a partial ordering.
     *
     * A foreign id fails on its OWN field (`ids.3`) with the `exists` rule's message, exactly as
     * a per-id `exists` rule would have reported it — `addFailure` runs it through the same
     * message pipeline. Only once every id is known to be an entry does the count matter: with
     * no duplicates (`distinct`) and nothing foreign, matching counts proves the list is the
     * whole set.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $entries = array_flip($this->entryIds());
            $ids = (array) $this->input('ids');
            $foreign = false;

            foreach ($ids as $key => $id) {
                if (! isset($entries[$id])) {
                    $validator->addFailure('ids.'.$key, 'exists', ['playlist_tracks', 'id']);
                    $foreign = true;
                }
            }

            if (! $foreign && count($ids) !== count($entries)) {
                $validator->errors()->add('ids', __('playlist.validation')['tracks.incomplete']);
            }
        });
    }

    /**
     * Every entry id of the routed playlist, read once per request.
     *
     * Memoised because both the length bound in {@see rules} and the membership check in
     * {@see withValidator} need it, and the point of reading it at all is that it is ONE read.
     * Runs only after `authorize()` has passed, so a stranger's request never reaches it.
     *
     * @return list<string>
     */
    private function entryIds(): array
    {
        return $this->entryIds ??= PlaylistTrack::query()
            ->where('playlist_id', $this->editedPlaylist()?->id)
            ->pluck('id')
            ->all();
    }
}
