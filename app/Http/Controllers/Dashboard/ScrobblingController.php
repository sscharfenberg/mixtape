<?php

declare(strict_types=1);

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\ScrobbleToken;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The devices that scrobble to this account, at `/dashboard/scrobbling` — where a reader connects a
 * phone and revokes one (docs/scrobbling.md).
 *
 * A DASHBOARD SUBPAGE, reached from a section on the dashboard, for the export presets' reason: a
 * list of unknown length has no business in the middle of a settings page — and this one carries a
 * mint dialog and a setup address besides.
 *
 * Each row carries the two counters, because they answer the question a reader has after setting a
 * phone up: is it working? "12 counted, 0 not in MixTape" says yes; "0 counted, 40 not in MixTape"
 * says the app talks to the server and none of what it plays is a song here.
 */
class ScrobblingController extends Controller
{
    /** Render the reader's devices, oldest first, with the address to set them up with. */
    public function __invoke(Request $request): Response
    {
        return Inertia::render('Dashboard/Scrobbling/ScrobblingPage', [
            'tokens' => $request->user()->scrobbleTokens()
                ->orderBy('created_at')
                ->orderBy('id')
                ->get()
                ->map(fn (ScrobbleToken $token): array => [
                    'id' => $token->id,
                    'name' => $token->name,
                    'matched' => $token->matched_count,
                    'unmatched' => $token->unmatched_count,
                    // Raw instants, formatted by the client in the reader's locale.
                    'createdAt' => $token->created_at?->toIso8601String(),
                    'lastUsedAt' => $token->last_used_at?->toIso8601String(),
                ])
                ->all(),
            'endpoint' => ScrobbleToken::endpoint(),
            'maxTokens' => ScrobbleToken::MAX_PER_USER,
        ]);
    }
}
