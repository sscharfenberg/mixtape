<?php

namespace App\Http\Requests\Mixes;

use App\Http\Requests\Mixes\Concerns\AuthorizesMixOwnership;
use App\Http\Requests\Playlists\Concerns\ValidatesExportOptions;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validate a mix's .m3u export — `GET /mixes/{mix}/export`, its owner only, with the same three
 * options a playlist's export takes.
 */
class ExportMixRequest extends FormRequest
{
    use AuthorizesMixOwnership;
    use ValidatesExportOptions;
}
