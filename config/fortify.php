<?php

use Laravel\Fortify\Features;

return [

    /*
    |--------------------------------------------------------------------------
    | Fortify Guard
    |--------------------------------------------------------------------------
    |
    | Here you may specify which authentication guard Fortify will use while
    | authenticating users. This value should correspond with one of your
    | guards that is already present in your "auth" configuration file.
    |
    */

    'guard' => 'web',

    /*
    |--------------------------------------------------------------------------
    | Fortify Password Broker
    |--------------------------------------------------------------------------
    |
    | Here you may specify which password broker Fortify can use when a user
    | is resetting their password. This configured value should match one
    | of your password brokers setup in your "auth" configuration file.
    |
    */

    'passwords' => 'users',

    /*
    |--------------------------------------------------------------------------
    | Username / Email
    |--------------------------------------------------------------------------
    |
    | This value defines which model attribute should be considered as your
    | application's "username" field. Typically, this might be the email
    | address of the users but you are free to change this value here.
    |
    | Out of the box, Fortify expects forgot password and reset password
    | requests to have a field named 'email'. If the application uses
    | another name for the field you may define it below as needed.
    |
    */

    // MixTape authenticates by the account name, not email.
    // 'email' still names the column used for password-reset lookups later on.
    'username' => 'name',

    'email' => 'email',

    /*
    |--------------------------------------------------------------------------
    | Lowercase Usernames
    |--------------------------------------------------------------------------
    |
    | This value defines whether usernames should be lowercased before saving
    | them in the database, as some database system string fields are case
    | sensitive. You may disable this for your application if necessary.
    |
    */

    // Names are case-preserving, so do not fold the login identifier to lowercase.
    'lowercase_usernames' => false,

    /*
    |--------------------------------------------------------------------------
    | Home Path
    |--------------------------------------------------------------------------
    |
    | Here you may configure the path where users will get redirected during
    | authentication or password reset when the operations are successful
    | and the user is authenticated. You are free to change this value.
    |
    */

    'home' => '/dashboard',

    /*
    |--------------------------------------------------------------------------
    | Fortify Routes Prefix / Subdomain
    |--------------------------------------------------------------------------
    |
    | Here you may specify which prefix Fortify will assign to all the routes
    | that it registers with the application. If necessary, you may change
    | subdomain under which all of the Fortify routes will be available.
    |
    */

    'prefix' => '',

    'domain' => null,

    /*
    |--------------------------------------------------------------------------
    | Fortify Routes Middleware
    |--------------------------------------------------------------------------
    |
    | Here you may specify which middleware Fortify will assign to the routes
    | that it registers with the application. If necessary, you may change
    | these middleware but typically this provided default is preferred.
    |
    */

    'middleware' => ['web'],

    /*
    |--------------------------------------------------------------------------
    | Rate Limiting
    |--------------------------------------------------------------------------
    |
    | By default, Fortify will throttle logins to five requests per minute for
    | every email and IP address combination. However, if you would like to
    | specify a custom rate limiter to call then you may specify it here.
    |
    */

    'limiters' => [
        'login' => 'login',
        'two-factor' => 'two-factor',
    ],

    /*
    |--------------------------------------------------------------------------
    | Register View Routes
    |--------------------------------------------------------------------------
    |
    | Here you may specify if the routes returning views should be disabled as
    | you may not need them when building your own application. This may be
    | especially true if you're writing a custom single-page application.
    |
    */

    // Off: FortifyServiceProvider calls Fortify::ignoreRoutes(), so every route
    // (including the GET /login view) is declared explicitly in routes/web.php.
    'views' => false,

    /*
    |--------------------------------------------------------------------------
    | Passkeys
    |--------------------------------------------------------------------------
    |
    | Fortify hands these to laravel/passkeys, defaulting the relying party to
    | the host of APP_URL and the allowed origins to APP_URL itself — which is
    | right for every real deployment, so neither key is set unless the
    | environment says so. Only the end-to-end suite does: it serves on
    | 127.0.0.1, and WebAuthn refuses an IP address as a relying party, so the
    | passkey spec runs on `localhost` (tests/e2e/support/environment.ts).
    |
    | A key that is absent falls through to Fortify's default; a key present
    | with a null value would not, hence the filter — which also drops an empty
    | string, because `PASSKEYS_RELYING_PARTY_ID=` in a .env reads as '' rather
    | than null, and an empty relying party refuses every ceremony.
    |
    | A passkey is bound to the relying party for good: changing the
    | canonical host strands every passkey on the old one
    | (docs/self-hosting/04-going-public.md).
    |
    */

    'passkeys' => array_filter([
        'relying_party_id' => env('PASSKEYS_RELYING_PARTY_ID'),
        'allowed_origins' => array_values(array_filter(explode(',', (string) env('PASSKEYS_ALLOWED_ORIGINS', '')))) ?: null,
    ], fn ($value) => $value !== null && $value !== ''),

    /*
    |--------------------------------------------------------------------------
    | Features
    |--------------------------------------------------------------------------
    |
    | Some of the Fortify features are optional. You may disable the features
    | by removing them from this array. You're free to only remove some of
    | these features or you can even remove all of these if you need to.
    |
    */

    'features' => [
        // Onboarding is invite-only: registration is ENABLED, but both the routes
        // (routes/web.auth.php) and the user-creation action
        // (App\Actions\Fortify\CreateNewUser) require a valid one-time invite code
        // (App\Models\Invite, minted via `php artisan app:invite`). There is no
        // open self-service signup — a valid invite link is mandatory.
        Features::registration(),
        //
        // Email verification IS enabled: registration creates an unverified user,
        // sends a verification email (App\Notifications\VerifyEmailNotification),
        // and login is blocked until the address is confirmed
        // (App\Actions\Fortify\EnsureEmailIsVerified), with a "resend verification"
        // endpoint for a link that expired (routes/web.auth.php). Note: with
        // MAIL_MAILER=log the link lands in the log until a mail relay is configured.
        Features::emailVerification(),
        //
        // Password reset ("forgot password / username", App\Http\Controllers\Auth\
        // ForgotController + NewPasswordController) is enabled.
        Features::resetPasswords(),
        //
        // Two-factor auth (opt-in per user, never forced — CLAUDE.md → Auth &
        // sharing). 'confirm' requires the user to verify a TOTP code before
        // enrollment completes; 'confirmPassword' gates every 2FA management
        // route behind a fresh password confirmation (POST /confirm-password →
        // App\Http\Controllers\Auth\ConfirmPasswordController). Routes are declared
        // explicitly in routes/web.auth.php (Fortify::ignoreRoutes() is on).
        Features::twoFactorAuthentication(['confirm' => true, 'confirmPassword' => true]),
        //
        // Passkeys — an ADDITIONAL way to sign in, never a replacement for the password
        // (docs/passkeys.md). 'confirmPassword' puts adding and removing one behind a
        // fresh password confirmation, the same gate the 2FA management routes have:
        // without it a borrowed session could plant a passkey of its own and keep the
        // account for good. Routes in routes/web.auth.php.
        Features::passkeys(['confirmPassword' => true]),
        //
        // The dashboard's profile/password forms (App\Http\Controllers\Dashboard\
        // DashboardController + App\Actions\Fortify\UpdateUserProfileInformation /
        // UpdateUserPassword).
        Features::updateProfileInformation(),
        Features::updatePasswords(),
    ],

];
