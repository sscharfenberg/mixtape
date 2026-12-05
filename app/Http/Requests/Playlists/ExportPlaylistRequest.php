<?php

namespace App\Http\Requests\Playlists;

use App\Http\Requests\Playlists\Concerns\AuthorizesPlaylistAccess;
use App\Http\Requests\Playlists\Concerns\ValidatesExportOptions;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The .m3u download's options (`GET /playlists/{playlist}/export`).
 *
 * EVERY OPTION IS VALIDATED BEFORE THE SERVICE SEES IT. Passed through raw, `encoding` would
 * hand any string a caller liked to `mb_convert_encoding`, and `format` would decide a branch
 * on an unchecked request value. Both are `in:` rules, drawn from the service's own constants
 * (see the trait, which the collection export shares).
 *
 * The options arrive as QUERY PARAMS because the download is a plain GET the browser performs
 * itself — see PlaylistExportController for why that beats a fetch-and-blob.
 *
 * What is left here is the OWNERSHIP: a playlist that is not the reader's answers 404.
 */
class ExportPlaylistRequest extends FormRequest
{
    use AuthorizesPlaylistAccess;
    use ValidatesExportOptions;
}
