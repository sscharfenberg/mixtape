<?php

namespace App\Http\Responses\Concerns;

use App\Models\User;
use Illuminate\Http\Request;
use Laravel\Fortify\Features;

/**
 * The "welcome back" toast every completed sign-in flashes — and, after a PASSWORD sign-in by
 * a reader with no passkey yet, the offer of one.
 *
 * ONE DEFINITION FOR THE THREE WAYS IN (password, password + two-factor code, passkey), because
 * the toast is what tells a reader the sign-in worked, and three copies would drift into three
 * different greetings.
 *
 * THE OFFER IS THE ONLY PLACE PASSKEYS ARE ADVERTISED (docs/passkeys.md). Signing in lands on
 * the music, not on the dashboard where passkeys are managed, so without it nobody would come
 * across the feature. It is made on a password sign-in only, and only while the account holds
 * no passkey — a reader who already has one has heard the news — and it rides in the toast
 * rather than in a banner, so it costs a reader who is not interested one glance.
 *
 * The toast carrying the offer stays longer (and pauses under the pointer, ToastContainer) because
 * it holds a link: three seconds is enough to read "welcome back", not to decide to click.
 */
trait FlashesWelcome
{
    /** How long the plain greeting stays — the fast login/logout toast. */
    private const int WELCOME_DURATION = 3000;

    /** How long the greeting stays when it carries the passkey offer and its link. */
    private const int OFFER_DURATION = 12000;

    /**
     * Flash the greeting for the reader who has just signed in.
     *
     * `$byPassword` says how they got here. The offer is decided on it and on the account's own
     * passkeys, never on the browser: whether THIS device can make one is a question only the
     * page can answer, and the dashboard section the link leads to says so where it cannot.
     */
    private function flashWelcome(Request $request, bool $byPassword): void
    {
        $user = $request->user();
        $offer = $byPassword && $user instanceof User && $this->shouldOfferPasskey($user);
        $session = $request->session();

        $session->flash('message', $offer
            ? __('flash.login.welcome_passkey', ['name' => $user->name])
            : __('flash.login.welcome', ['name' => $user?->name]));
        $session->flash('type', 'success');
        $session->flash('duration', $offer ? self::OFFER_DURATION : self::WELCOME_DURATION);

        if ($offer) {
            $session->flash('action', [
                'label' => __('flash.login.passkey_action'),
                'href' => route('dashboard', absolute: false).'#passkeysSection',
            ]);
        }
    }

    /**
     * Whether to offer a passkey to this reader: the feature is on and they hold none yet.
     *
     * `exists()` stops at the first row of the indexed `user_id`, so the question costs one
     * index probe on a sign-in.
     */
    private function shouldOfferPasskey(User $user): bool
    {
        return Features::enabled(Features::passkeys()) && ! $user->passkeys()->exists();
    }
}
