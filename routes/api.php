<?php

use App\Http\Controllers\ListenBrainz\SubmitListensController;
use App\Http\Controllers\ListenBrainz\UserListensController;
use App\Http\Controllers\ListenBrainz\ValidateTokenController;
use App\Http\Middleware\AuthenticateScrobbleToken;
use Illuminate\Support\Facades\Route;

/*
 * THE APP'S ONE MACHINE-FACING ENDPOINT, and the one exception to "no REST API": a scrobbler app
 * on a phone speaks the ListenBrainz protocol and nothing else, so this answers in it
 * (docs/scrobbling.md). Everything a PERSON uses stays Inertia.
 *
 * Under `/api` and in the stateless `api` group: no session, no cookie, no CSRF token — a device
 * token in the `Authorization` header is the whole of the authentication, checked per request.
 * `api/*` is also where bootstrap/app.php renders exceptions as JSON, so a 404 or a 429 reaches the
 * app as a body it can read rather than an HTML page.
 *
 * The address a reader types into the app is `<APP_URL>/api/listenbrainz`; the app appends `/1/…`
 * itself, as it would for listenbrainz.org.
 *
 * Beyond receiving listens, the app reads three things back on its home screen — the token
 * owner's recent listens, their total and what is playing now. They answer for the OWNER ONLY
 * (UserListensController says why), and `{user}` takes any characters, because an account name
 * may hold a slash.
 *
 * ONE BUCKET FOR EVERY ROUTE, keyed by address — the throttle runs before any token is read, so it
 * also bounds what a stranger guessing tokens can send. A listen arrives once per song; even a
 * cache flush is a handful of requests of up to a thousand listens each.
 */
Route::prefix('listenbrainz/1')
    ->middleware('throttle:120,1,listenbrainz')
    ->group(function () {
        Route::get('/validate-token', ValidateTokenController::class)->name('listenbrainz.validate-token');

        Route::middleware(AuthenticateScrobbleToken::class)->group(function () {
            Route::post('/submit-listens', SubmitListensController::class)->name('listenbrainz.submit-listens');

            Route::get('/user/{user}/listens', [UserListensController::class, 'listens'])
                ->where('user', '.+')
                ->name('listenbrainz.listens');
            Route::get('/user/{user}/listen-count', [UserListensController::class, 'count'])
                ->where('user', '.+')
                ->name('listenbrainz.listen-count');
            Route::get('/user/{user}/playing-now', [UserListensController::class, 'playingNow'])
                ->where('user', '.+')
                ->name('listenbrainz.playing-now');
        });
    });
