<?php

namespace App\Http\Requests\Playlists;

use App\Models\Playlist;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * The reader's playlists in a new order (`PUT /playlists/order`).
 *
 * No `authorize()`, and ownership is not skipped — it is VALIDATION here rather than a
 * permission, because the answer is per-id: each id is checked against the reader's own
 * playlists, so a foreign or invented id fails on the field that carries it instead of
 * 404-ing the whole request. That also means an ordering can never be applied to somebody
 * else's row, which is the only thing that would actually be dangerous about this endpoint.
 * OWN playlists, not every one the reader may edit: `position` is the owner's listing order,
 * so a collaborator has no number of theirs to write on a playlist they were invited to.
 *
 * THE LIST MUST BE COMPLETE, checked in `withValidator`. Renumbering only the ids sent would
 * leave every unlisted playlist on its old number, interleaved with the new ones — an order
 * the reader never asked for and cannot see the logic of. The UI always sends the whole
 * listing, so requiring it costs nothing and turns a confusing half-write into a 422.
 *
 * ONE QUERY ANSWERS BOTH, not one per id: the reader's playlist ids are read once
 * ({@see ownIds}) and every sent id is looked up in that set in PHP, so no id from the body is
 * ever bound into SQL and a long body costs no more queries than a short one.
 */
class ReorderPlaylistsRequest extends FormRequest
{
    /**
     * How many ids a body may carry at the least — the floor of the bound in {@see rules}.
     *
     * Far past any listing a person drags by hand, while still a number: without it, a body the
     * size of the request limit (some fifty thousand uuids) would be examined id by id before
     * the completeness check could refuse it.
     */
    public const MAX_PLAYLISTS = 1_000;

    /**
     * Stop at the first attribute that fails, so an over-long body is refused on `ids` alone.
     *
     * `ids` is validated before the `ids.*` it expands into, and without this every one of those
     * would still be checked after the length had already failed — the work the bound exists to
     * spare. Nothing is lost: the UI reads no field of this endpoint's errors, and each later
     * check only means anything once the earlier ones have passed.
     */
    protected $stopOnFirstFailure = true;

    /** @var list<string>|null the reader's own playlist ids, memoised by {@see ownIds} */
    private ?array $ownIds = null;

    /**
     * The shape of the order: a non-empty list of distinct uuids, bounded in length.
     *
     * The bound is never below the reader's own count (nothing caps how many playlists one
     * person makes) and never below {@see MAX_PLAYLISTS}, so a stale order one id longer than
     * the listing (a playlist deleted in another tab) still fails on the id that went rather
     * than on its length.
     */
    public function rules(): array
    {
        $max = max(self::MAX_PLAYLISTS, count($this->ownIds()));

        return [
            'ids' => ['required', 'array', 'min:1', 'max:'.$max],
            // Scoped to the reader in `withValidator`: that is what stops an ordering reaching
            // another account.
            'ids.*' => ['required', 'uuid', 'distinct'],
        ];
    }

    /**
     * Reject an id that is not one of the reader's playlists, then a partial ordering.
     *
     * A foreign or invented id fails on its OWN field (`ids.1`) with the `exists` rule's message,
     * as a per-id `exists` rule would have reported it. Only once every id is the reader's does
     * the count matter: with no duplicates (`distinct`) and nothing foreign, matching counts
     * proves the list is the whole set.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $owned = array_flip($this->ownIds());
            $ids = (array) $this->input('ids');
            $foreign = false;

            foreach ($ids as $key => $id) {
                if (! isset($owned[$id])) {
                    $validator->addFailure('ids.'.$key, 'exists', ['playlists', 'id']);
                    $foreign = true;
                }
            }

            if (! $foreign && count($ids) !== count($owned)) {
                $validator->errors()->add('ids', __('playlist.validation')['ids.incomplete']);
            }
        });
    }

    /**
     * Every playlist id the reader owns, read once per request.
     *
     * Memoised because the length bound in {@see rules} and the membership check in
     * {@see withValidator} both need it, and the point of reading it is that it is ONE read.
     *
     * @return list<string>
     */
    private function ownIds(): array
    {
        return $this->ownIds ??= Playlist::query()
            ->where('user_id', $this->user()->id)
            ->pluck('id')
            ->all();
    }
}
