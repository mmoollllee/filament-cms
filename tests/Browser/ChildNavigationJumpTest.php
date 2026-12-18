<?php

use Pest\Browser\Api\AwaitableWebpage;
use Pest\Browser\Enums\BrowserType;
use Pest\Browser\Playwright\Playwright;

/**
 * Where keyboard focus goes when a link jumps within a standalone page. siteChildNavigation
 * scrolls to the target itself (below the sticky header) and so takes the browser's own
 * jump away: the focus has to follow, or a skip link moves the page while the next Tab
 * still starts from the link.
 */
function visitChildPage(): AwaitableWebpage
{
    // Once Alpine has started the scope, its link handler is in place.
    return visit('/child-page', ['viewport' => ['width' => 390, 'height' => 844]])
        ->assertScript("document.querySelector('[x-data]')._x_dataStack !== undefined");
}

/** The visitor presses `$key` once: Tab, with Option in Safari, which otherwise leaves links out. */
function pressKeyOnChildPage(AwaitableWebpage $page, string $key): void
{
    $modifier = $key === 'Tab' && Playwright::defaultBrowserType() === BrowserType::SAFARI ? 'Alt' : null;

    if ($modifier !== null) {
        $page->page()->keyDown($modifier);
    }

    $page->page()->keyDown($key);
    $page->page()->keyUp($key);

    if ($modifier !== null) {
        $page->page()->keyUp($modifier);
    }
}

it('hands the focus to the content a skip link jumps to', function () {
    $page = visitChildPage();

    pressKeyOnChildPage($page, 'Tab');
    $page->assertScript("document.activeElement.getAttribute('href') === '#inhalt'");

    pressKeyOnChildPage($page, 'Enter');
    $page->assertScript("document.activeElement.id === 'inhalt'");

    // On from the content, not back at the header.
    pressKeyOnChildPage($page, 'Tab');
    $page->assertScript("document.activeElement.getAttribute('href') === '/eins'")
        ->assertNoJavaScriptErrors();
});

it('lets the next Tab go on from a target that takes no focus of its own', function () {
    $page = visitChildPage();

    $page->click('header a[href="#kontakt"]')
        ->assertScript("document.activeElement.id === 'kontakt'");

    pressKeyOnChildPage($page, 'Tab');
    $page->assertScript("document.activeElement.getAttribute('href') === '/zwei'")
        // Focusable for that once only.
        ->assertScript("document.getElementById('kontakt').hasAttribute('tabindex')", false)
        ->assertNoJavaScriptErrors();
});
