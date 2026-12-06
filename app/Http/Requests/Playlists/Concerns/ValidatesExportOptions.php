<?php

namespace App\Http\Requests\Playlists\Concerns;

use App\Services\Playlists\PlaylistExport;
use Illuminate\Validation\Rule;

/**
 * The choices an .m3u export is made with — format, encoding, and the two path prefixes —
 * shared by the requests that take them.
 *
 * ONE PLAYLIST AND ALL OF THEM ASK THE SAME QUESTIONS, because every one is answered by the
 * device that will play the file rather than by what is being exported — so the rules, the
 * defaults and the messages belong in one place. Written twice they would drift, and the drift
 * would be a reader whose car preset works from a playlist's own page and not from the listing.
 *
 * TWO PREFIXES, `prefix` for a song and `audiobook_prefix` for an audiobook chapter, because a
 * stored path is relative to its own area's root and a device keeps the two areas apart
 * (PlaylistExport's class docblock). Both are validated identically: they are the same kind of
 * value about a different folder.
 *
 * A trait rather than a base class, the standing rule here: {@see ExportPlaylistRequest} also
 * needs ownership of the routed playlist, and the collection export has no subject to own.
 */
trait ValidatesExportOptions
{
    /**
     * Fill in what was not asked for, BEFORE the rules see it — so `in:` validates the value
     * that will actually be used rather than an absent one.
     *
     * The prefixes' defaults are config rather than literals, since they are the options that
     * depend on where the reader keeps their files. A reader with an export preset never
     * reaches them: the dialog sends their own values.
     *
     * `?prefix=` IS NOT AN ABSENT PREFIX, and telling the two apart is the whole of the care in
     * {@see normalisePrefix}.
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'format' => $this->input('format', 'simple'),
            'encoding' => $this->input('encoding', 'UTF-8'),
            'prefix' => $this->normalisePrefix(
                $this->input('prefix', config('mixtape.playlists.export.path_prefix'))
            ),
            'audiobook_prefix' => $this->normalisePrefix(
                $this->input('audiobook_prefix', config('mixtape.playlists.export.audiobook_path_prefix'))
            ),
        ]);
    }

    /**
     * One prefix as the rules should see it: trimmed, and '' for an emptied field.
     *
     * `ConvertEmptyStringsToNull` runs before this, so an explicitly emptied field arrives as
     * null WITH ITS KEY PRESENT — which means `input()`'s default never fires for it, and the
     * empty prefix that relative paths depend on would fall through as null. It is put back as
     * ''; only a value that is neither a string nor null (an array from a hand-written query)
     * passes through untouched, for the `string` rule to refuse rather than for a cast to die on.
     */
    private function normalisePrefix(mixed $prefix): mixed
    {
        return match (true) {
            is_string($prefix) => trim($prefix),
            $prefix === null => '',
            default => $prefix,
        };
    }

    /**
     * `format` and `encoding` are drawn from the service's own constants, so the list cannot
     * drift from what it can actually render.
     *
     * Each prefix is a path typed by a person, and never touched as one by this app — it is
     * only concatenated into the file's text, so it needs a length bound rather than a
     * filesystem check. A LINE BREAK is the one character that turns a prefix into forged
     * content: it would split the .m3u into extra lines the reader never wrote, `#EXTM3U` among
     * them. `not_regex` rather than `doesnt_contain`, which is an ARRAY rule — pointed at a
     * string it fails every value, including the default.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $prefix = ['present', 'string', 'max:255', 'not_regex:/[\r\n]/'];

        return [
            'format' => ['required', Rule::in(PlaylistExport::FORMATS)],
            'encoding' => ['required', Rule::in(PlaylistExport::ENCODINGS)],
            'prefix' => $prefix,
            'audiobook_prefix' => $prefix,
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return __('playlist.export');
    }
}
