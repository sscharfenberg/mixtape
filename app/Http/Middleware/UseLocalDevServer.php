<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets a browser on the developer's workstation load the frontend from the Vite dev server running
 * there, while the PHP is the dev site's. The dev site therefore runs no dev server of its own, and
 * needs no port, proxy or firewall rule for one.
 *
 * The dev site sets `mixtape.dev_server.url` (`DEV_SERVER_URL`, `http://localhost:5173`); nothing else
 * does, and production is refused whatever it sets. A browser opts in with `?dev-server=on` on any
 * page, which sets a cookie for {@see self::LIFETIME_DAYS} days, and out with `?dev-server=off`. While
 * the cookie is set, `@vite` points at that URL instead of the built bundle, the way a `public/hot`
 * file does, and the browser resolves `localhost` to its own machine. Every other browser, and the
 * same one without the cookie, keeps the built bundle.
 *
 * The URL comes from the configuration only, never from the request: a cookie can switch the dev
 * server on, not name where scripts come from.
 *
 * Runs before {@see ContentSecurityPolicy}, which sends no policy while Vite runs hot. Global rather
 * than in the web group, so a 404 page follows the switch too, and so it reads and writes its cookie
 * unencrypted (`bootstrap/app.php` exempts it from encryption).
 */
class UseLocalDevServer
{
    /** The cookie that switches the dev server on, and the query parameter that sets it. */
    public const NAME = 'dev-server';

    /** How long a browser that opted in keeps loading from the dev server: across restarts, not forever. */
    public const LIFETIME_DAYS = 30;

    /**
     * Point `@vite` at the configured dev server for a browser that opted in, then set or clear the
     * opt-in cookie when this request carried the switch. Does nothing at all where no dev server is
     * configured, and in production whatever is configured.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $url = config('mixtape.dev_server.url');
        if (! is_string($url) || $url === '' || app()->isProduction()) {
            return $next($request);
        }

        $switch = $request->query(self::NAME);
        $useDevServer = match ($switch) {
            'on' => true,
            'off' => false,
            default => $request->cookies->has(self::NAME),
        };

        if ($useDevServer) {
            Vite::useHotFile(self::hotFile($url));
        }

        $response = $next($request);

        if ($switch === 'on') {
            $response->headers->setCookie(cookie(self::NAME, '1', self::LIFETIME_DAYS * 24 * 60));
        } elseif ($switch === 'off') {
            $response->headers->setCookie(cookie()->forget(self::NAME));
        }

        return $response;
    }

    /**
     * The hot file naming the dev server, written when it is missing or names another URL. A file of
     * its own rather than `public/hot`, which would switch every browser over. `File::replace` renames
     * a finished temporary file into place, so a concurrent request never reads it half written.
     */
    private static function hotFile(string $url): string
    {
        $path = storage_path('framework/dev-server.hot');
        if (! is_file($path) || file_get_contents($path) !== $url) {
            File::replace($path, $url);
        }

        return $path;
    }
}
