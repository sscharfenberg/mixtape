<?php

namespace App\Http\Controllers\Mixes;

use App\Http\Controllers\Concerns\SendsAttachments;
use App\Http\Controllers\Controller;
use App\Http\Requests\Mixes\ExportMixRequest;
use App\Models\Mix;
use App\Services\Mixes\MixTracks;
use App\Services\Playlists\PlaylistExport;
use Symfony\Component\HttpFoundation\Response;

/**
 * A mix as a downloadable .m3u (`GET /mixes/{mix}/export`) — the songs it holds at the moment
 * of the download, in its order, written by the same PlaylistExport a playlist's file is.
 *
 * A SNAPSHOT, necessarily: a file on a phone cannot follow the rules. That is what the export
 * is for — the mix as it stands, to take somewhere the app is not.
 */
class MixExportController extends Controller
{
    use SendsAttachments;

    /** Write the file with the options the export modal chose (ExportMixRequest validates them). */
    public function __invoke(ExportMixRequest $request, Mix $mix): Response
    {
        $options = $request->validated();
        $body = PlaylistExport::renderEntries(
            MixTracks::for($mix)->exportRows(),
            $options['format'],
            $options['encoding'],
            $options['prefix'],
            // A mix is music only (MixRule says why), so no entry takes this — passed for the
            // one signature every export renders through.
            $options['audiobook_prefix'],
        );

        return response($body, Response::HTTP_OK, [
            'Content-Type' => 'audio/x-mpegurl; charset='.$options['encoding'],
            'Content-Length' => (string) strlen($body),
            'Content-Disposition' => $this->attachment(PlaylistExport::filenameFor($mix->name, 'mix'), 'mix.m3u'),
        ]);
    }
}
