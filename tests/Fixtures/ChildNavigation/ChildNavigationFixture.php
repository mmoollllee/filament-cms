<?php

namespace Mmoollllee\Cms\Tests\Fixtures\ChildNavigation;

use Illuminate\Routing\Router;
use Mmoollllee\Cms\Tests\Fixtures\Onepager\OnepagerFixture;

/**
 * A standalone page for the browser tests: the scope of the package's standalone shell
 * (siteChildNavigation) around a skip link, a sticky header and content with an anchor,
 * driven by the frontend runtime the onepager fixture serves.
 */
final class ChildNavigationFixture
{
    public static function routes(Router $router): void
    {
        $router->get('/child-page', fn (): string => view()->file(__DIR__.'/page.blade.php', [
            'importMap' => OnepagerFixture::importMap(),
        ])->render());
    }
}
