<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Features;

class DashboardController extends Controller
{
    /**
     * Display the authenticated user's dashboard.
     *
     * Where an account is administered: export presets, password, profile,
     * two-factor auth and deletion, preceded by signposts to the reader's share
     * links and their invites. The shares signpost reads a shared prop; the invites
     * one is drawn for an account that may mint (`auth.user.canInvite`, shared) or
     * still owns invites to withdraw (`hasInvites`, sent here — only this page asks).
     *
     * The two-factor section (Dashboard/TwoFactor) is driven by three props:
     * whether the user currently has 2FA enabled, and — read from the feature's
     * options — whether enrollment needs a TOTP confirmation step and whether
     * management actions need a fresh password confirmation.
     */
    public function __invoke(Request $request): Response
    {
        return Inertia::render('Dashboard/DashboardPage', [
            'twoFactorEnabled' => $request->user()->hasEnabledTwoFactorAuthentication(),
            // Whether this account owns any invites at all — what draws the invites signpost for
            // an account that is no longer an admin, so it can still withdraw them. `exists()`
            // reads the one indexed foreign key and stops at the first row.
            'hasInvites' => $request->user()->invites()->exists(),
            'requiresConfirmation' => Features::optionEnabled(Features::twoFactorAuthentication(), 'confirm'),
            'requiresPasswordConfirmation' => Features::optionEnabled(Features::twoFactorAuthentication(), 'confirmPassword'),
        ]);
    }
}
