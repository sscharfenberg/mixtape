<?php

namespace App\Http\Responses;

use App\Http\Responses\Concerns\FlashesWelcome;
use App\Services\Auth\LandingPage;
use Illuminate\Http\JsonResponse;
use Laravel\Passkeys\Contracts\PasskeyLoginResponse as PasskeyLoginResponseContract;
use Symfony\Component\HttpFoundation\Response;

class PasskeyLoginResponse implements PasskeyLoginResponseContract
{
    use FlashesWelcome;

    /**
     * Response for a sign-in with a passkey — the same landing and the same greeting as a password.
     *
     * The package's default would send the reader to `config('passkeys.redirect')`, one fixed
     * path. A passkey is a third way through the same door, so it lands exactly where the other
     * two do: the link the reader was bounced from if there is one, otherwise
     * {@see LandingPage}'s area. Two ways of signing in landing in different places would be a
     * difference nobody chose.
     *
     * The login page posts the assertion with `fetch` and navigates itself, so the JSON branch is
     * the one that runs; the redirect branch keeps a non-JSON caller working. No passkey offer in
     * the toast, obviously — the reader just used one.
     *
     * @param  mixed  $request
     * @return Response
     */
    public function toResponse($request)
    {
        $this->flashWelcome($request, byPassword: false);

        if ($request->wantsJson()) {
            return new JsonResponse([
                'redirect' => redirect()->intended(LandingPage::path())->getTargetUrl(),
            ]);
        }

        return redirect()->intended(LandingPage::path());
    }
}
