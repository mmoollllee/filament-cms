<?php

/**
 * The menu in the floating header of the package's onepager. The header brings no Alpine
 * scope of its own there: what it binds are members of the page's scope (siteOnepager).
 */

use Illuminate\Foundation\Testing\RefreshDatabase;
use Mmoollllee\Cms\Tests\Fixtures\Onepager\OnepagerFixture;
use Workbench\App\Models\Tenant;

uses(RefreshDatabase::class);

it('closes the menu on Escape', function () {
    $header = view('cms::partials.floating-header', [
        'isOnepager' => true,
        'tenant' => Tenant::factory()->create(),
        'sectionLinks' => [['href' => '/onepager/intro', 'path' => '/onepager/intro', 'label' => 'Intro']],
        'legalLinks' => [],
    ])->render();

    app()->instance(OnepagerFixture::class, new OnepagerFixture(
        ['/onepager/intro' => 1200],
        html: ['/onepager/intro' => $header],
    ));

    $flyout = "getComputedStyle(document.querySelector('.flyout')).display";

    $page = visit('/onepager/intro')
        ->assertScript($flyout, 'none')
        ->click('.nav-menu-btn')
        ->assertScript($flyout, 'block');

    $page->page()->keyDown('Escape');
    $page->page()->keyUp('Escape');

    $page->assertScript($flyout, 'none')
        ->assertScript("document.querySelector('.nav-menu-btn').getAttribute('aria-expanded')", 'false')
        ->assertNoJavaScriptErrors();
});
