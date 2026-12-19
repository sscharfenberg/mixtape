<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Vite;
use Illuminate\Testing\TestResponse;

abstract class TestCase extends BaseTestCase
{
    /**
     * Point Vite's hot file at a path that never exists, so every test sees the built bundle.
     *
     * `public/hot` is written by `npm run dev` on the machine running the suite, and the dev site's
     * workflow keeps that server running for hours. Read from there, it would turn on hot mode — no
     * nonce, no policy, different tags — for any test that renders `@vite`, and a green suite would
     * depend on whether a developer happened to have Vite open. A test about hot mode names its own
     * file (`Vite::useHotFile`).
     */
    protected function setUp(): void
    {
        parent::setUp();

        Vite::useHotFile(storage_path('framework/testing/no-dev-server.hot'));
    }

    /**
     * One Inertia prop, by dot path, with a failure that names it.
     *
     * `assertInertia` is the right tool for asserting a prop, and this is for the other case:
     * CAPTURING one to compare against something else — two responses' totals, a value the test
     * then sorts, an id it needs for a second request. The fluent assertion cannot hand a value
     * back, so those tests reached through `->viewData('page')['props'][...]` instead.
     *
     * The reach works and loses the diagnostics: a renamed or missing prop surfaces as "Undefined
     * array key", naming neither the prop nor the page, several frames from the test. Here the
     * failure says which path was absent and lists what the page actually sent.
     *
     * @param  string  $path  dot path into the props, e.g. `table.total` or `songs.popular.0.id`
     */
    protected function inertiaProp(TestResponse $response, string $path): mixed
    {
        $page = $response->viewData('page');

        $this->assertIsArray($page, 'The response did not render an Inertia page at all.');

        $value = data_get($page['props'] ?? [], $path, $missing = new \stdClass);

        $this->assertNotSame($missing, $value, sprintf(
            "The Inertia page has no prop `%s`.\nComponent: %s\nProps present: %s",
            $path,
            $page['component'] ?? '(none)',
            implode(', ', array_keys($page['props'] ?? [])) ?: '(none)'
        ));

        return $value;
    }
}
