<?php

namespace App\Actions\Fortify;

use App\Models\User;
use App\Rules\PasswordEntropy;
use App\Services\Auth\UserSessions;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Laravel\Fortify\Contracts\UpdatesUserPasswords;

/**
 * Update the authenticated user's password.
 *
 * Same password rules as registration / reset (App\Actions\Fortify\
 * CreateNewUser, App\Http\Controllers\Auth\NewPasswordController): the
 * zxcvbn entropy gate plus Laravel's default complexity rule.
 *
 * Validation goes through the injected request (not the $input array), same
 * as CreateNewUser: only $request->validate() applies Laravel's
 * Precognition-Validate-Only rule filtering, so the dashboard's per-field
 * live validation checks just the field that changed instead of the whole
 * form (a plain Validator::make(...)->validate() call ignores that header
 * entirely and always validates every rule).
 *
 * THE CURRENT PASSWORD IS CHECKED ON A REAL SUBMIT ONLY. Live validation is counted in a
 * bucket of its own at five times the route's ceiling (App\Http\Middleware\ThrottleRequests),
 * so a `current_password` rule answering on blur would be a password oracle that a hijacked
 * session could ask far faster than `/confirm-password` allows. On a precognitive request the
 * field is checked for presence alone; whether it is RIGHT is said once, on save, under the
 * route's own `password-update` ceiling.
 *
 * A CHANGED PASSWORD SIGNS OUT EVERY OTHER DEVICE. Whoever else held a session — or a
 * remember-me cookie — opened it with the old password, and changing a password is most often
 * what someone does on suspecting exactly that. See signOutEverywhereElse().
 */
class UpdateUserPassword implements UpdatesUserPasswords
{
    /** Inject the request so $request->validate() honours Precognition's per-field validation (see the class docblock). */
    public function __construct(protected Request $request) {}

    /**
     * Validate and update the user's password, then end the account's other sessions.
     *
     * @param  array<string, string>  $input
     */
    public function update(User $user, array $input): void
    {
        $currentPassword = $this->request->isPrecognitive()
            ? ['required', 'string']
            : ['required', 'string', 'current_password:web'];

        precognitive(fn () => $this->request->validate([
            'current_password' => $currentPassword,
            'password' => ['required', 'string', Password::default(), new PasswordEntropy],
            'password_confirmation' => ['required', 'string', 'same:password'],
        ]));

        $user->forceFill([
            'password' => Hash::make($this->request->input('password')),
            'remember_token' => Str::random(60),
        ])->save();

        $this->signOutEverywhereElse($user);
    }

    /**
     * End every session of this account but the current one, and keep this device remembered.
     *
     * The rows go (UserSessions), and the remember token rotated in update() turns away every
     * remember-me cookie issued before it — including THIS device's, which is the one cookie
     * worth keeping. So when the request carries one, the guard signs the user in again with
     * "remember" set, which issues a cookie for the new token; that also gives the session a
     * fresh id, as a sign-in should. Without a cookie there is nothing to re-issue and the
     * session simply carries on.
     */
    private function signOutEverywhereElse(User $user): void
    {
        UserSessions::endOthers($user, $this->request->session()->getId());

        $guard = Auth::guard(config('fortify.guard'));

        if ($guard instanceof SessionGuard && $this->request->cookies->has($guard->getRecallerName())) {
            $guard->login($user, remember: true);
        }
    }
}
