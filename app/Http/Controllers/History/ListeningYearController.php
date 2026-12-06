<?php

declare(strict_types=1);

namespace App\Http\Controllers\History;

use App\Http\Controllers\Controller;
use App\Services\History\ListeningYear;
use App\Support\InstanceCalendar;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * THE READER'S YEAR IN LISTENING (`GET /history/year/{year?}`, route `history.year`, behind auth)
 * — the listening history read as a whole year rather than day by day: how much, what most, and
 * when.
 *
 * A SUBPAGE OF THE HISTORY, not a page of its own, because it is the same events summed rather
 * than listed — and the history is where a reader who wonders "what did I listen to" already is.
 *
 * WITHOUT A YEAR IT OPENS ON THE ONE A READER MEANS: the current year when it has listening in
 * it, otherwise the latest year that does (in early January, last year is the interesting one).
 * "Current" is the instance's calendar (App\Support\InstanceCalendar), the same one the year's
 * listens are counted on — in Berlin, half past midnight on New Year's Day is already the new
 * year while UTC is still in the old one. The URL then names no year, which is right for the
 * history page's link — "your year" — while the switcher's links each name theirs, so any year
 * is bookmarkable.
 *
 * NO FORM REQUEST, and that is the honest shape rather than an omission: the one input is the
 * year in the path, which the router already narrows to 1900–2099, and there is no subject to
 * guard — every figure is scoped to `$request->user()` (App\Services\History\ListeningYear), so a
 * URL can only ever name a year of the reader's OWN listening. A year with none is a real page
 * with an empty state, not an error.
 */
class ListeningYearController extends Controller
{
    /** Render one year of the reader's listening, and the years they can switch between. */
    public function __invoke(Request $request, ?string $year = null): Response
    {
        $user = $request->user();
        $years = ListeningYear::years($user);
        $current = InstanceCalendar::configured()->currentYear();

        $shown = $year !== null
            ? (int) $year
            : (in_array($current, $years, true) ? $current : ($years[0] ?? $current));

        return Inertia::render('History/Year/YearPage', [
            'year' => $shown,
            // Newest first — the order the switcher draws them in.
            'years' => $years,
            'listening' => ListeningYear::of($user, $shown),
        ]);
    }
}
