<?php

namespace App\Http\Controllers\Mixes;

use App\Enums\MixRule;
use App\Enums\MixSort;
use App\Http\Controllers\Controller;
use App\Http\Requests\Mixes\EditMixRequest;
use App\Http\Requests\Mixes\StoreMixRequest;
use App\Http\Requests\Mixes\UpdateMixRequest;
use App\Models\Artist;
use App\Models\Genre;
use App\Models\Mix;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Creating and editing a mix — its name, blurb, rules, order and size — through ONE page in
 * both directions, the shape PlaylistMetadataController has and for its reasons: the same
 * fields, the same rules, and a page that only has to ask whether it was handed a mix.
 *
 * A SAVE LANDS ON THE MIX, not the listing. A playlist is filled by hand afterwards, so its
 * form returns to the list; a mix is its rules, and the first thing anybody wants after setting
 * them is to see what they came to.
 */
class MixMetadataController extends Controller
{
    /** The empty form. */
    public function create(): Response
    {
        return $this->form(null);
    }

    /**
     * Keep a new mix. A unique-name race between the validator and the insert is answered as the
     * validator would have answered it, rather than as a 500.
     */
    public function store(StoreMixRequest $request): RedirectResponse
    {
        try {
            $mix = $request->user()->mixes()->create($request->mixAttributes());
        } catch (UniqueConstraintViolationException) {
            throw $this->nameTaken();
        }

        return $this->done($request, 'flash.mix.created', $mix);
    }

    /** The form over an existing mix. EditMixRequest has refused anybody but its owner. */
    public function edit(EditMixRequest $request, Mix $mix): Response
    {
        return $this->form($mix);
    }

    /** Save the changed fields — the same race answer as {@see store}. */
    public function update(UpdateMixRequest $request, Mix $mix): RedirectResponse
    {
        try {
            $mix->update($request->mixAttributes());
        } catch (UniqueConstraintViolationException) {
            throw $this->nameTaken();
        }

        return $this->done($request, 'flash.mix.updated', $mix);
    }

    /**
     * Render the page, for a new mix or an existing one.
     *
     * THE WHOLE CATALOGUE OF GENRES AND ARTISTS GOES WITH IT, as `{id, name}` pairs for the two
     * pickers: a few hundred short rows, and a picker that has them all can filter as the reader
     * types without a request per keystroke.
     *
     * An existing mix's lists are narrowed to ids that still exist. A rescan may have removed a
     * genre or an artist the mix names; leaving its id in would make the form submit a value the
     * validator then refuses, with no chip on screen to explain which. Dropping it here means the
     * next save simply stores what the rule already matched — nothing.
     */
    private function form(?Mix $mix): Response
    {
        $genres = Genre::query()->orderBy('name')->orderBy('id')->get(['id', 'name']);
        $artists = Artist::query()->orderBy('name')->orderBy('id')->get(['id', 'name']);

        $rules = $mix?->rules ?? [];
        $known = [
            MixRule::Genres->value => $genres->pluck('id')->flip(),
            MixRule::Artists->value => $artists->pluck('id')->flip(),
        ];

        foreach ($known as $key => $ids) {
            if (isset($rules[$key])) {
                $rules[$key] = array_values(array_filter((array) $rules[$key], fn (string $id): bool => $ids->has($id)));
            }
        }

        return Inertia::render('Playlists/MixMetadata/MixMetadataPage', [
            'mix' => $mix === null ? null : [
                'id' => $mix->id,
                'name' => $mix->name,
                'description' => $mix->description,
                'rules' => (object) $rules,
                'sort' => $mix->sort->value,
                'size' => $mix->size,
            ],
            'genres' => $genres->map(fn (Genre $genre): array => ['id' => $genre->id, 'name' => $genre->name])->all(),
            'artists' => $artists->map(fn (Artist $artist): array => ['id' => $artist->id, 'name' => $artist->name])->all(),
            'sorts' => array_map(fn (MixSort $sort): string => $sort->value, MixSort::cases()),
            'maxSize' => Mix::MAX_SIZE,
            'defaultSize' => Mix::DEFAULT_SIZE,
            'maxList' => MixRule::MAX_LIST,
        ]);
    }

    /** The validator's own sentence for a taken name, for the race it lost. */
    private function nameTaken(): ValidationException
    {
        return ValidationException::withMessages(['name' => __('mix.validation')['name.unique']]);
    }

    /** Flash the outcome and go to the mix — see the class note on why there. */
    private function done(Request $request, string $key, Mix $mix): RedirectResponse
    {
        $request->session()->flash('message', __($key, ['name' => $mix->name]));
        $request->session()->flash('type', 'success');

        return to_route('mixes.show', $mix);
    }
}
