<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\NewPasswordRequest;
use App\Models\User;
use App\Services\Auth\UserSessions;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Features;

/**
 * The "reset password" step of the forgot-password flow: the link from
 * PasswordResetLinkNotification lands here with `email`/`token` query
 * parameters.
 *
 * A RESET LINK PROVES THE MAILBOX, NOT THE SECOND FACTOR. Whoever holds the link controls the
 * address, which is why a successful reset also counts as confirming it — and is all a reset
 * proves, which is why an account with two-factor authentication is not signed in by one: it
 * is sent to the login form with its new password, where the challenge still stands between
 * the mailbox and a session. An account without 2FA has nothing further to prove and lands on
 * the dashboard, signed in.
 *
 * Either way every session the account held before is ended. They were opened with the old
 * password, and a reset is what someone does on losing it — or on suspecting that somebody
 * else has it.
 */
class NewPasswordController extends Controller
{
    /**
     * Display the password reset form.
     *
     * Validates the reset token via Fortify's password broker up front so a
     * dead/expired link bounces straight back to /forgot with an error toast
     * instead of leaving the user on a form that can only fail.
     */
    public function show(Request $request): Response|RedirectResponse
    {
        $user = User::query()->where('email', $request->string('email')->value())->first();

        if (! $user || ! Password::broker(config('fortify.passwords'))->tokenExists($user, $request->string('token')->value())) {
            $request->session()->flash('message', __('passwords.token'));
            $request->session()->flash('type', 'error');

            return redirect()->route('forgot');
        }

        return Inertia::render('Auth/ResetPasswordPage', [
            'email' => $request->string('email')->value(),
            'token' => $request->string('token')->value(),
        ]);
    }

    /**
     * Reset the user's password.
     *
     * NewPasswordRequest carries the rules — including the strength policy behind the
     * live meter; the actual reset is delegated to Fortify's password broker, which
     * re-validates the token before invoking the closure below. What follows a success is
     * the class note's: every old session ended, then a sign-in for an account without 2FA
     * and the login form for one with it.
     *
     * An unknown address and a bad token get ONE answer, the token's. They are the same
     * outcome to an honest reader — this link does not work — and two answers would make the
     * form say which addresses have accounts.
     */
    public function store(NewPasswordRequest $request): RedirectResponse
    {
        $resetUser = null;

        $status = Password::broker(config('fortify.passwords'))->reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (User $user, string $password) use (&$resetUser) {
                $user->forceFill([
                    'password' => Hash::make($password),
                    'remember_token' => Str::random(60),
                ])->save();

                event(new PasswordReset($user));

                // The link reached this address, so the address is confirmed.
                if (! $user->hasVerifiedEmail()) {
                    $user->markEmailAsVerified();
                    event(new Verified($user));
                }

                $resetUser = $user;
            }
        );

        if ($status !== Password::PASSWORD_RESET || ! $resetUser instanceof User) {
            return back()->withErrors(['email' => $status === Password::RESET_THROTTLED
                ? __('passwords.throttled')
                : __('passwords.token')]);
        }

        UserSessions::endAll($resetUser);

        $request->session()->flash('message', __('passwords.reset'));
        $request->session()->flash('type', 'success');

        if ($this->holdsSecondFactor($resetUser)) {
            return redirect()->route('login');
        }

        Auth::guard(config('fortify.guard'))->login($resetUser);

        return redirect(config('fortify.home'));
    }

    /**
     * Whether signing this account in takes a second factor the reset link cannot stand in for.
     *
     * The same question Fortify's login pipeline asks before it issues the challenge — a
     * CONFIRMED secret where the feature requires confirmation — so an account is held back here
     * exactly when the login form would challenge it, and an enrolment abandoned half-way does
     * not lock its owner out of the shortcut.
     */
    private function holdsSecondFactor(User $user): bool
    {
        return Features::enabled(Features::twoFactorAuthentication())
            && $user->hasEnabledTwoFactorAuthentication();
    }
}
