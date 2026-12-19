<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\EnsureEmailIsVerified;
use App\Actions\Fortify\UpdateUserPassword;
use App\Actions\Fortify\UpdateUserProfileInformation;
use App\Actions\Passkeys\VerifyPasskey;
use App\Http\Responses\FailedTwoFactorLoginResponse;
use App\Http\Responses\LoginResponse;
use App\Http\Responses\LogoutResponse;
use App\Http\Responses\PasskeyLoginResponse;
use App\Http\Responses\PasswordUpdateResponse;
use App\Http\Responses\ProfileInformationUpdatedResponse;
use App\Http\Responses\RegisterResponse;
use App\Http\Responses\TwoFactorConfirmedResponse;
use App\Http\Responses\TwoFactorDisabledResponse;
use App\Http\Responses\TwoFactorLoginResponse;
use App\Models\Passkey;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\AttemptToAuthenticate;
use Laravel\Fortify\Actions\EnsureLoginIsNotThrottled;
use Laravel\Fortify\Actions\PrepareAuthenticatedSession;
use Laravel\Fortify\Contracts\FailedTwoFactorLoginResponse as FailedTwoFactorLoginResponseContract;
use Laravel\Fortify\Contracts\LoginResponse as LoginResponseContract;
use Laravel\Fortify\Contracts\LogoutResponse as LogoutResponseContract;
use Laravel\Fortify\Contracts\PasswordUpdateResponse as PasswordUpdateResponseContract;
use Laravel\Fortify\Contracts\ProfileInformationUpdatedResponse as ProfileInformationUpdatedResponseContract;
use Laravel\Fortify\Contracts\RedirectsIfTwoFactorAuthenticatable;
use Laravel\Fortify\Contracts\RegisterResponse as RegisterResponseContract;
use Laravel\Fortify\Contracts\TwoFactorConfirmedResponse as TwoFactorConfirmedResponseContract;
use Laravel\Fortify\Contracts\TwoFactorDisabledResponse as TwoFactorDisabledResponseContract;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse as TwoFactorLoginResponseContract;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Actions\VerifyPasskey as BaseVerifyPasskey;
use Laravel\Passkeys\Contracts\PasskeyLoginResponse as PasskeyLoginResponseContract;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Passkeys;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Do not let Fortify auto-register its default route set. Every route
        // (including the GET /login view) is declared explicitly in routes/web.php
        // so the app only exposes the endpoints it actually uses, and the wiring
        // stays greppable end-to-end.
        Fortify::ignoreRoutes();

        // Custom login/logout responses flash a quick toast message, then redirect — login to
        // whichever area the library actually holds (App\Services\Auth\LandingPage, not
        // config('fortify.home'), for this one path), logout to '/'.
        // Bound here — the app provider registers after Fortify's, so these
        // override Fortify's default responses. See app/Http/Responses.
        $this->app->singleton(LoginResponseContract::class, LoginResponse::class);
        $this->app->singleton(LogoutResponseContract::class, LogoutResponse::class);

        // With email verification on, registration must NOT drop the user on the
        // dashboard (the account can't be used yet). This response logs the
        // just-created user back out and sends them to the landing page with a
        // "check your email" toast. See App\Http\Responses\RegisterResponse.
        $this->app->singleton(RegisterResponseContract::class, RegisterResponse::class);

        // Fortify's default password-update response only flashes a plain
        // `status` session key (no message text) — override it so the
        // dashboard's password form gets the same toast as login/logout.
        $this->app->singleton(PasswordUpdateResponseContract::class, PasswordUpdateResponse::class);

        // Fortify's default just redirects back to the dashboard regardless of
        // outcome — but changing the email revokes verification, and the
        // dashboard route is `verified`-guarded, so that redirect would end on
        // `verification.notice` and its generic "please verify" sign-out. This
        // signs the session out itself, with a message that says why.
        // See App\Http\Responses\ProfileInformationUpdatedResponse.
        $this->app->singleton(ProfileInformationUpdatedResponseContract::class, ProfileInformationUpdatedResponse::class);

        // Two-factor auth responses (config/fortify.php → twoFactorAuthentication).
        // LoginResponse (above) already handles the JSON login handshake that the
        // challenge flow rides on. These cover the challenge outcome and the
        // enroll/disable toasts; enable itself uses Fortify's default response.
        $this->app->singleton(TwoFactorLoginResponseContract::class, TwoFactorLoginResponse::class);
        $this->app->singleton(FailedTwoFactorLoginResponseContract::class, FailedTwoFactorLoginResponse::class);
        $this->app->singleton(TwoFactorConfirmedResponseContract::class, TwoFactorConfirmedResponse::class);
        $this->app->singleton(TwoFactorDisabledResponseContract::class, TwoFactorDisabledResponse::class);

        // Passkeys (config/fortify.php → passkeys; docs/passkeys.md). The response lands a
        // passkey sign-in where the other two land and greets it the same way; the action
        // answers "this passkey is not registered here" under a key of its own, so the login
        // page can tell the browser to forget it. See both classes.
        $this->app->singleton(PasskeyLoginResponseContract::class, PasskeyLoginResponse::class);
        $this->app->bind(BaseVerifyPasskey::class, VerifyPasskey::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Fortify's RegisteredUserController resolves this to build a new user on
        // POST /register; our action gates creation on a valid one-time invite
        // (App\Models\Invite). Registration is enabled in config/fortify.php.
        Fortify::createUsersUsing(CreateNewUser::class);

        // Backs the dashboard's profile/password forms (App\Http\Controllers\Dashboard\
        // DashboardController). Enabled via Features::updateProfileInformation()/
        // updatePasswords() in config/fortify.php.
        Fortify::updateUserProfileInformationUsing(UpdateUserProfileInformation::class);
        Fortify::updateUserPasswordsUsing(UpdateUserPassword::class);

        $this->configureEmailVerification();
        $this->configureLoginPipeline();
        $this->configurePasskeys();
        $this->configureRateLimiting();
    }

    /**
     * Point laravel/passkeys at the app's model and hold a passkey sign-in to the password's rules.
     *
     * THE MODEL is the package's with a UUID key (App\Models\Passkey says why); registering it
     * here is what makes the package's actions create and look up rows of that class.
     *
     * THE GATE is the one rule of the password pipeline a passkey would otherwise walk past. A
     * passkey can only be made by a signed-in, verified account, but the address can change
     * afterwards — and changing it revokes verification (UpdateUserProfileInformation). The
     * password sign-in refuses such an account (EnsureEmailIsVerified); without this, the
     * passkey sign-in would let it in, only for the `verified` middleware to throw it out again
     * on the first page. Refused here, under its own key, with the password path's own words.
     *
     * The two-factor challenge is deliberately NOT repeated: a passkey asks for the device AND
     * its fingerprint, face or PIN (user verification is required, GenerateVerificationOptions),
     * which is already two factors (docs/passkeys.md).
     */
    private function configurePasskeys(): void
    {
        Passkeys::usePasskeyModel(Passkey::class);

        Passkeys::authorizeLoginUsing(function (Request $request, PasskeyUser $user): bool {
            if (Features::enabled(Features::emailVerification())
                && $user instanceof MustVerifyEmail
                && ! $user->hasVerifiedEmail()) {
                throw ValidationException::withMessages([
                    'unverified' => __('auth.email_not_verified'),
                ]);
            }

            return true;
        });
    }

    /**
     * Point Laravel's email-verification link at our named `verify-email` route.
     *
     * Only wired when the feature is enabled. The URL is the standard signed,
     * time-limited link (default 60 min — config/auth.php → verification.expire),
     * carrying the user id and a sha1 of their email as {id}/{hash}, which
     * VerifyEmailController re-checks.
     */
    private function configureEmailVerification(): void
    {
        if (! Features::enabled(Features::emailVerification())) {
            return;
        }

        VerifyEmail::createUrlUsing(function ($notifiable) {
            return URL::temporarySignedRoute(
                'verify-email',
                Carbon::now()->addMinutes(Config::get('auth.verification.expire', 60)),
                ['id' => $notifiable->getKey(), 'hash' => sha1($notifiable->getEmailForVerification())]
            );
        });
    }

    /**
     * Configure the login authentication pipeline.
     *
     * Kept FEATURE-AWARE rather than assuming 2FA: the redirect drops out via the null
     * filter when the feature is off, so an instance that disables it in config/fortify.php
     * needs no change here. 2FA is a per-user choice and never forced, but it is available.
     * Throttling is handled by the route-level `throttle:login` middleware, so
     * EnsureLoginIsNotThrottled is skipped while config('fortify.limiters.login')
     * is set.
     */
    private function configureLoginPipeline(): void
    {
        Fortify::authenticateThrough(function (Request $request) {
            return array_filter([
                config('fortify.limiters.login') ? null : EnsureLoginIsNotThrottled::class,
                Features::enabled(Features::emailVerification()) ? EnsureEmailIsVerified::class : null,
                Features::enabled(Features::twoFactorAuthentication()) ? RedirectsIfTwoFactorAuthenticatable::class : null,
                AttemptToAuthenticate::class,
                PrepareAuthenticatedSession::class,
            ]);
        });
    }

    /**
     * Configure the login / two-factor / auth-mail rate limiters.
     *
     * All three are registered up front, and all three are reachable: `login` on the form,
     * `two-factor` on the challenge, and `auth-mail` on the two routes that send mail.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower($request->input(Fortify::username())).'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });

        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        // For the routes that SEND mail (`forgot.store`, `verification.resend.store`).
        //
        // SIX SENDS A MINUTE PER IP, and that number is the anti-abuse gate that
        // stops someone flooding a victim's inbox — it is not to be loosened.
        //
        // It says nothing about Precognition, deliberately, even though these forms
        // validate-on-blur against this same route — so without help, live validation
        // shares the send budget and an honest reader's typing earns them a 429. The
        // obvious fix here — `isPrecognitive() ? perMinute(30) : perMinute(6)` — does
        // not work, twice over, and both reasons are worth knowing. A named
        // limiter's counter is keyed `md5($name . $limit->key)`, so two arms
        // passing the same `by($request->ip())` are ONE bucket with two ceilings:
        // six validations still refused the send. And `isPrecognitive()` reads an
        // attribute that `HandlePrecognitiveRequests` sets, while a limiter runs
        // inside the throttle middleware — which deliberately comes FIRST — so the
        // branch was never taken at all.
        //
        // App\Http\Middleware\ThrottleRequests now separates validate-only traffic
        // for every throttle in the app, this one included: six sends here, thirty
        // validations in a counter of their own.
        RateLimiter::for('auth-mail', function (Request $request) {
            return Limit::perMinute(6)->by($request->ip());
        });
    }
}
