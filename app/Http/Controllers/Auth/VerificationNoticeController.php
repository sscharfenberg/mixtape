<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\Auth\LandingPage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Where the `verified` middleware sends a signed-in session whose address is unconfirmed
 * (`GET /verify-email`, route `verification.notice` — the name the framework's middleware
 * redirects to, so it is fixed).
 *
 * HOW A SESSION GETS HERE. Signing in requires a confirmed address (EnsureEmailIsVerified), so
 * an unverified session is one that was already open when the address stopped being confirmed:
 * changing the e-mail on another device clears `email_verified_at`, and only the session that
 * made the change is signed out by ProfileInformationUpdatedResponse. Every other device is
 * still signed in, and its next page lands here.
 *
 * IT SIGNS THE SESSION OUT, because that is the state the login gate would have put it in: this
 * app has no "please verify" page for a signed-in user, and the way back is the link in the new
 * mail followed by a normal sign-in. The message is the one the login form gives an unverified
 * account. A session that IS verified has no business here and is sent where a sign-in lands,
 * still signed in — so a link to this URL cannot be used to sign anybody out.
 *
 * Behind `auth`, never `guest`: a guest has no address to confirm, and `verification.resend`,
 * the guest-only page for an expired link, would bounce a signed-in session straight back to
 * `verified` and round again.
 */
class VerificationNoticeController extends Controller
{
    /** Sign an unverified session out to the login form; send a verified one where sign-ins land. */
    public function __invoke(Request $request): RedirectResponse
    {
        if ($request->user()->hasVerifiedEmail()) {
            return redirect(LandingPage::path());
        }

        Auth::guard(config('fortify.guard'))->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $request->session()->flash('message', __('auth.email_not_verified'));
        $request->session()->flash('type', 'error');

        return redirect()->route('login');
    }
}
