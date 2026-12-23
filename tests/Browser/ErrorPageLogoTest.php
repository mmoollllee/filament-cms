<?php

/**
 * The branded error pages — 404, and errors/layout behind 403, 500 and 503 — show the whole
 * logo on a phone. They set its height, so a company name written in one line got wider than
 * the screen: cut off on both sides, on a page that scrolled sideways.
 */

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Mmoollllee\Cms\Enums\TenantVisibility;
use Mmoollllee\Cms\Http\Middleware\EnsureTenantIsVisible;
use Mmoollllee\Cms\Support\Tenancy\CurrentTenant;
use Workbench\App\Models\Tenant;

uses(RefreshDatabase::class);

it('shows the whole logo on a phone, however wide it is', function (TenantVisibility $visibility, string $code) {
    Tenant::factory()->create(['primary_domain' => '127.0.0.1', 'logo_path' => '/logo.svg', 'visibility' => $visibility]);

    // What an app brings along: the gate in front of its pages, the error views it published,
    // and the site in every view.
    Route::getRoutes()->getByName('content.show')->middleware(EnsureTenantIsVisible::class);
    config()->push('view.paths', dirname(__DIR__, 2).'/resources/views');
    View::composer('errors*', fn ($view) => $view->with('tenant', app(CurrentTenant::class)->get()));

    $page = visit('/unknown', ['viewport' => ['width' => 390, 'height' => 844]])->assertSeeIn('.error-code', $code);
    $page->script(<<<'JS'
        document.querySelector('.error-logo').src = 'data:image/svg+xml,' + encodeURIComponent(
            '<svg xmlns="http://www.w3.org/2000/svg" width="1200" height="100"><rect width="1200" height="100" /></svg>'
        )
        JS);
    $page->assertScript("document.querySelector('.error-logo').naturalWidth === 1200");

    $seen = $page->script(<<<'JS'
        (() => {
            const logo = document.querySelector('.error-logo');
            const { left, right, width, height } = logo.getBoundingClientRect();

            return {
                scrollsSideways: document.documentElement.scrollWidth > window.innerWidth,
                cutOff: left < 0 || right > window.innerWidth,
                squashed: getComputedStyle(logo).objectFit !== 'contain' && Math.abs(width / height - 12) > 0.1,
            };
        })()
        JS);

    expect($seen)->toBe(['scrollsSideways' => false, 'cutOff' => false, 'squashed' => false]);
})->with([
    'on the 404 page' => [TenantVisibility::Public, '404'],
    'on the page of a closed site' => [TenantVisibility::Members, '403'],
]);
