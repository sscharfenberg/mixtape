<?php

namespace App\Http\Controllers;

use App\Http\Requests\Locale\UpdateLocaleRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

/**
 * Switch the active locale.
 *
 * The language switcher POSTs here (a plain `fetch`, not an Inertia visit) after
 * it has already flipped vue-i18n client-side, so this only needs to persist the
 * choice: to the DB for authenticated users, to the session for guests. Returns
 * JSON so the fire-and-forget fetch has something to resolve against. Which codes
 * exist is UpdateLocaleRequest's to say.
 */
class LocaleController extends Controller
{
    /**
     * Persist the chosen locale where this caller keeps it, and answer it back.
     *
     * A signed-in reader's choice goes on their account so it follows them to another device
     * and into their mail; a guest has only the session to keep it in.
     */
    public function update(UpdateLocaleRequest $request): JsonResponse
    {
        $locale = $request->validated('locale');

        if (Auth::check()) { // persist to the user's column
            Auth::user()->update(['locale' => $locale]);
        } else { // persist to the guest session
            session(['locale' => $locale]);
        }

        app()->setLocale($locale);

        return response()->json(['locale' => $locale]);
    }
}
