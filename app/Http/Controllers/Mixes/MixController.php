<?php

namespace App\Http\Controllers\Mixes;

use App\Enums\MixRule;
use App\Http\Controllers\Controller;
use App\Http\Requests\Mixes\ShowMixRequest;
use App\Models\Artist;
use App\Models\ExportPreset;
use App\Models\Genre;
use App\Models\Mix;
use App\Services\Mixes\MixTracks;
use App\Services\Playlists\ExportPresetRows;
use Inertia\Inertia;
use Inertia\Response;

/**
 * One mix's page (`GET /mixes/{mix}`, route `mixes.show`) — its rules in words, and the songs
 * they come to right now (docs/mixes.md).
 *
 * THE SONGS ARE RESOLVED HERE, ON EVERY VISIT (MixTracks), and go over whole with the page for
 * the reason PlaylistController gives: every song is on screen and each row plays the mix from
 * that point, so the queue payload IS the page's content. The rows are shaped exactly like a
 * playlist's so the same list draws them.
 *
 * NO PLAY COUNTS, unlike a playlist's page. A playlist's count says how much of a fixed list has
 * been listened to; a mix's songs move with its owner's listening — "not played in ninety days"
 * drops a song the moment it is played — so a count over today's songs answers no question
 * anybody asks.
 */
class MixController extends Controller
{
    /** Render the mix. ShowMixRequest has already refused anybody but its owner with a 404. */
    public function __invoke(ShowMixRequest $request, Mix $mix): Response
    {
        $songs = MixTracks::for($mix);
        $rows = $songs->pageRows();

        return Inertia::render('Playlists/Mix/MixPage', [
            'mix' => [
                'id' => $mix->id,
                'name' => $mix->name,
                'description' => $mix->description,
                'rules' => (object) ($mix->rules ?? []),
                'sort' => $mix->sort->value,
                'size' => $mix->size,
                'tracks' => count($rows),
                'duration' => $songs->duration(),
                // Raw ISO-8601, formatted on the page; null while nothing has changed since it
                // was made — the rule PlaylistController::facts spells out.
                'createdAt' => $mix->created_at?->toIso8601String(),
                'updatedAt' => $mix->updated_at === null || $mix->updated_at->equalTo($mix->created_at)
                    ? null
                    : $mix->updated_at->toIso8601String(),
            ],
            'ruleNames' => self::ruleNames($mix),
            'tracks' => $rows,
            'covers' => $songs->covers(),
            // The export modal's fallback prefix and the reader's presets — the props the
            // playlist page sends for the same dialog, minus the audiobook prefix: a mix is
            // music only (MixRule says why), so its dialog draws no field for it.
            'exportPrefix' => (string) config('mixtape.playlists.export.path_prefix'),
            'exportPresets' => ExportPresetRows::for(
                ExportPreset::query()->where('user_id', $request->user()->id)->inReadingOrder()->get()
            ),
        ]);
    }

    /**
     * The names behind the ids the two list rules store, for the sentence that states them
     * ("Genres: Metal, Doom").
     *
     * Only the ids the mix names, not the whole catalogue — the page says what the rules are, it
     * does not offer to change them. An id a rescan has since removed simply has no name here
     * and is left out of the sentence, which matches what it filters: nothing.
     *
     * @return array{genres: array<string, string>, artists: array<string, string>}
     */
    public static function ruleNames(Mix $mix): array
    {
        $rules = $mix->rules ?? [];

        return [
            'genres' => (object) Genre::query()
                ->whereIn('id', (array) ($rules[MixRule::Genres->value] ?? []))
                ->pluck('name', 'id')
                ->all(),
            'artists' => (object) Artist::query()
                ->whereIn('id', (array) ($rules[MixRule::Artists->value] ?? []))
                ->pluck('name', 'id')
                ->all(),
        ];
    }
}
