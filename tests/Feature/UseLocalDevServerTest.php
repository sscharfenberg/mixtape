<?php

namespace Tests\Feature;

use App\Http\Middleware\UseLocalDevServer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Vite;
use Tests\TestCase;

/**
 * The dev site's switch to the Vite dev server on the developer's workstation
 * (App\Http\Middleware\UseLocalDevServer): which requests get it, where the URL comes from, and that
 * the Content-Security-Policy, which would block the dev server's scripts, steps aside for it.
 *
 * THE RISK it guards is the switch reaching a browser it should not: production, a site with no dev
 * server configured, or a cookie that names a host of its own choosing and so decides where a page's
 * scripts come from.
 */
class UseLocalDevServerTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'http://localhost:5173';

    private const CSP = 'Content-Security-Policy';

    /** Two probe routes, one answering whether Vite runs hot and one rendering its tags; the policy enforced, so its header has one name. */
    protected function setUp(): void
    {
        parent::setUp();

        $this->withVite();
        config(['mixtape.csp.enforce' => true]);
        Route::get('/dev-server-probe', fn () => Vite::isRunningHot() ? 'hot' : 'built');
        Route::get('/dev-server-probe/tags', fn () => Blade::render("@vite('resources/app/main.ts')"));
    }

    /** The hot file is written into storage, which outlives the test. */
    protected function tearDown(): void
    {
        @unlink(storage_path('framework/dev-server.hot'));

        parent::tearDown();
    }

    /** Opting in points the page's tags at the dev server, remembers it, and drops the policy. */
    public function test_opting_in_loads_the_frontend_from_the_configured_dev_server(): void
    {
        config(['mixtape.dev_server.url' => self::URL]);

        $this->get('/dev-server-probe/tags?dev-server=on')
            ->assertSee(self::URL.'/@vite/client', escape: false)
            ->assertSee(self::URL.'/resources/app/main.ts', escape: false)
            ->assertCookie(UseLocalDevServer::NAME, '1', encrypted: false)
            ->assertHeaderMissing(self::CSP);
    }

    /** Opting in survives a browser restart: a session cookie would not. */
    public function test_the_cookie_lasts_thirty_days(): void
    {
        config(['mixtape.dev_server.url' => self::URL]);
        $this->freezeTime();

        $cookie = $this->get('/dev-server-probe?dev-server=on')
            ->getCookie(UseLocalDevServer::NAME, decrypt: false);

        $this->assertSame(now()->addDays(30)->getTimestamp(), $cookie?->getExpiresTime());
    }

    /** The cookie alone keeps the dev server on, on every later page. */
    public function test_the_cookie_keeps_the_dev_server_on(): void
    {
        config(['mixtape.dev_server.url' => self::URL]);

        $this->withUnencryptedCookie(UseLocalDevServer::NAME, '1')
            ->get('/dev-server-probe')
            ->assertSeeText('hot')
            ->assertHeaderMissing(self::CSP);
    }

    /** Opting out goes back to the built bundle, and to the policy, at once. */
    public function test_opting_out_serves_the_built_bundle_and_drops_the_cookie(): void
    {
        config(['mixtape.dev_server.url' => self::URL]);

        $this->withUnencryptedCookie(UseLocalDevServer::NAME, '1')
            ->get('/dev-server-probe?dev-server=off')
            ->assertSeeText('built')
            ->assertCookieExpired(UseLocalDevServer::NAME)
            ->assertHeader(self::CSP);
    }

    /** A browser that never opted in sees the dev site as everyone else does. */
    public function test_without_the_cookie_the_built_bundle_is_served(): void
    {
        config(['mixtape.dev_server.url' => self::URL]);

        $this->get('/dev-server-probe')
            ->assertSeeText('built')
            ->assertCookieMissing(UseLocalDevServer::NAME)
            ->assertHeader(self::CSP);
    }

    /** Where no dev server is configured, the switch is not even there to flip. */
    public function test_nothing_changes_while_no_dev_server_is_configured(): void
    {
        config(['mixtape.dev_server.url' => null]);

        $this->withUnencryptedCookie(UseLocalDevServer::NAME, '1')
            ->get('/dev-server-probe?dev-server=on')
            ->assertSeeText('built')
            ->assertCookieMissing(UseLocalDevServer::NAME)
            ->assertHeader(self::CSP);
    }

    /** Production ignores the setting, so a stray `DEV_SERVER_URL` cannot hand its pages to a workstation. */
    public function test_production_never_uses_a_dev_server(): void
    {
        config(['mixtape.dev_server.url' => self::URL]);
        $this->app->detectEnvironment(fn (): string => 'production');

        $this->withUnencryptedCookie(UseLocalDevServer::NAME, '1')
            ->get('/dev-server-probe?dev-server=on')
            ->assertSeeText('built')
            ->assertCookieMissing(UseLocalDevServer::NAME)
            ->assertHeader(self::CSP);
    }

    /** The cookie only switches the dev server on; a value naming another host must not decide where scripts come from. */
    public function test_the_url_comes_from_the_configuration_not_the_request(): void
    {
        config(['mixtape.dev_server.url' => self::URL]);

        $this->withUnencryptedCookie(UseLocalDevServer::NAME, 'https://attacker.example')
            ->get('/dev-server-probe/tags')
            ->assertSee(self::URL.'/@vite/client', escape: false)
            ->assertDontSee('attacker.example');
    }

    /** A changed `DEV_SERVER_URL` takes effect on the next request, not whenever the old file is cleared. */
    public function test_a_changed_url_rewrites_the_hot_file(): void
    {
        config(['mixtape.dev_server.url' => self::URL]);
        $this->get('/dev-server-probe?dev-server=on');

        config(['mixtape.dev_server.url' => 'http://localhost:5199']);
        $this->get('/dev-server-probe/tags?dev-server=on')
            ->assertSee('http://localhost:5199/@vite/client', escape: false);
    }

    /**
     * The app's own pages follow the switch too: the probes above prove the middleware, this proves
     * `bootstrap/app.php` runs it, before the policy, on a real page inside the web group.
     */
    public function test_a_real_page_loads_its_frontend_from_the_dev_server(): void
    {
        config(['mixtape.dev_server.url' => self::URL]);

        $this->withUnencryptedCookie(UseLocalDevServer::NAME, '1')
            ->get('/login')
            ->assertOk()
            ->assertSee(self::URL.'/@vite/client', escape: false)
            ->assertHeaderMissing(self::CSP);
    }
}
