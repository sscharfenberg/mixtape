<?php

declare(strict_types=1);

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\ScrobbleToken;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The step-by-step setup guide, at `/dashboard/scrobbling/guide`: Poweramp playing, Pano Scrobbler
 * reporting, this instance counting (docs/scrobbling.md).
 *
 * A PAGE OF ITS OWN rather than prose under the device list, because it is long — eight steps
 * with a screenshot each — and a reader follows it once, while the list is where they come back to.
 *
 * It sends the instance's REAL address, so the step that asks for one shows the reader exactly what
 * to type; the screenshots beside it show a placeholder domain, and say so.
 */
class ScrobblingGuideController extends Controller
{
    /** Render the guide with this instance's scrobble address filled in. */
    public function __invoke(): Response
    {
        return Inertia::render('Dashboard/Scrobbling/Guide/ScrobblingGuidePage', [
            'endpoint' => ScrobbleToken::endpoint(),
        ]);
    }
}
