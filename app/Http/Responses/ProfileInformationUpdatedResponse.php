<?php

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Laravel\Fortify\Contracts\ProfileInformationUpdatedResponse as ProfileInformationUpdatedResponseContract;
use Laravel\Fortify\Features;
use Symfony\Component\HttpFoundation\Response;

/**
 * Response after a successful profile update.
 *
 * Changing the email address revokes verification (App\Actions\Fortify\
 * UpdateUserProfileInformation), and the dashboard route is guarded by the
 * `verified` middleware. Fortify's default response just redirects back to the
 * dashboard regardless, which would immediately hit that middleware and end on
 * `verification.notice` — a sign-out with the generic "please verify" line,
 * which does not tell this reader that their own edit is the reason. So: log
 * the user out here and bounce to the guest landing page with a toast saying a
 * link went to the new address, same shape as RegisterResponse — they sign back
 * in once they've confirmed it. Keeping the same email just flashes success and
 * stays on the dashboard. Other devices signed in to the account meet
 * `verification.notice` on their next page (VerificationNoticeController).
 */
class ProfileInformationUpdatedResponse implements ProfileInformationUpdatedResponseContract
{
    /**
     * @param  mixed  $request
     */
    public function toResponse($request): JsonResponse|Response
    {
        if ($request->wantsJson()) {
            return new JsonResponse('', 200);
        }

        if (Features::enabled(Features::emailVerification()) && is_null($request->user()->email_verified_at)) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            $request->session()->flash('message', __('flash.profile.updated_email'));
            $request->session()->flash('type', 'success');

            return redirect()->route('home');
        }

        $request->session()->flash('message', __('flash.profile.updated'));
        $request->session()->flash('type', 'success');

        return back();
    }
}
