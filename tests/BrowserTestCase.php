<?php

namespace Mmoollllee\Cms\Tests;

use Illuminate\Foundation\Application;
use Mmoollllee\Cms\Tests\Fixtures\ChildNavigation\ChildNavigationFixture;
use Mmoollllee\Cms\Tests\Fixtures\Onepager\OnepagerFixture;

/**
 * The browser tests (tests/Browser, Chromium through pestphp/pest-plugin-browser): the
 * workbench app, answering in the test's own process, with the routes of the test
 * fixtures in front of its own.
 *
 * In front, because the workbench's catch-all frontend route (`/{path?}`) answers any
 * path a route registered after it would take — and Testbench registers the routes a
 * test defines (`defineRoutes()`) after the workbench's.
 */
abstract class BrowserTestCase extends TestCase
{
    /**
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        // Booted callbacks run in the order they were registered: this one before the
        // one Testbench registers right after this method to load the workbench routes.
        $app->booted(function () use ($app): void {
            OnepagerFixture::routes($app['router']);
            ChildNavigationFixture::routes($app['router']);
        });
    }
}
