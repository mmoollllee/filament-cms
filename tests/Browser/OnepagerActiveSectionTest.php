<?php

/**
 * Which section the onepager calls active — the URL, the title and the header indicator
 * follow it — and where the frontend runtime holds that section while the sections around
 * it load: on the phone-sized screen deep links went wrong on, in Chromium and — with
 * `composer test:webkit` — in WebKit, whose scroll anchoring cuts smooth scrolls short.
 *
 * The package shell renders every section and placeholder at least one screen tall. An
 * app's own shell may let sections take the height of their content and keep placeholders
 * small, and a gallery on a phone is a few screens tall. There the section whose centre
 * lay nearest the middle of the screen was not the one being read: right after a deep
 * link to a section taller than the screen, the small placeholder above it won, and the
 * drift correction then held that section in place while the one the link named was
 * pushed out of view.
 *
 * And where keyboard focus goes while the runtime scrolls and loads: Chromium starts the
 * tab order at whatever a script scrolled into view, and a placeholder that gives way to
 * its section takes the focus on it along.
 */

use Mmoollllee\Cms\Tests\Fixtures\Onepager\OnepagerFixture;
use Pest\Browser\Api\AwaitableWebpage;
use Pest\Browser\Enums\BrowserType;
use Pest\Browser\Playwright\Client;
use Pest\Browser\Playwright\Playwright;

/**
 * Sections in the height of their content, one of them several screens tall on a phone.
 *
 * @return array<string, int>
 */
function onepagerWithGallery(): array
{
    return [
        '/onepager/intro' => 700,
        '/onepager/services' => 900,
        '/onepager/team' => 1100,
        '/onepager/gallery' => 1800,
        '/onepager/contact' => 1000,
    ];
}

/**
 * The onepager of these sections, opened at `$path` on a phone-sized screen.
 *
 * @param  array<string, int>  $sections
 * @param  array<string, array<string, int>>  $anchors
 * @param  array<string, int>  $delays
 */
function visitOnepager(string $path, array $sections, bool $screenTall = false, bool $preloaded = false, array $anchors = [], array $delays = []): AwaitableWebpage
{
    app()->instance(OnepagerFixture::class, new OnepagerFixture($sections, $screenTall, $preloaded, $anchors, $delays));

    return visit($path, ['viewport' => ['width' => 390, 'height' => 844]])->assertPathIs($path);
}

/** Waits until `$condition`, a JavaScript expression, holds on the page. */
function waitForOnepager(AwaitableWebpage $page, string $condition): void
{
    foreach (range(1, 100) as $attempt) {
        if ($page->script($condition) === true) {
            return;
        }

        $page->wait(0.05);
    }

    throw new RuntimeException('Waited 5 seconds in vain for: '.$condition);
}

/**
 * What the onepager shows once nothing moves any more: its active section, the URL and
 * title that follow it, where each section is on the screen and which ones have loaded.
 * And whether it takes a menu link's smooth scroll to be still under way.
 *
 * Each read waits for a frame. A busy machine may draw none for a while, and what runs with
 * one (the opening jump, loading the sections on screen) is still to come then: the page
 * stood still because it had not started, and was taken for one at rest.
 *
 * @return array{active: ?string, scrolling: bool, url: string, title: string, scrollY: int, middle: int, sections: array<string, array{top: int, bottom: int}>, loaded: list<string>}
 */
function onepagerAtRest(AwaitableWebpage $page): array
{
    $read = fn (): array => $page->script(<<<'JS'
        (async () => {
            await new Promise((resolve) => requestAnimationFrame(resolve));

            const sections = [...document.querySelectorAll('.onepager-section')];
            const onepager = window.Alpine?.$data(document.getElementById('site-onepager'));

            return {
                active: onepager?.activePath ?? null,
                scrolling: onepager?.hold === 'scrolling',
                url: location.pathname,
                title: document.title,
                scrollY: Math.round(window.scrollY),
                middle: Math.round(window.innerHeight / 2),
                sections: Object.fromEntries(sections.map((section) => {
                    const rect = section.getBoundingClientRect();

                    return [section.dataset.path, { top: Math.round(rect.top), bottom: Math.round(rect.bottom) }];
                })),
                loaded: sections.filter((section) => section.dataset.loaded === 'true').map((section) => section.dataset.path),
            };
        })()
    JS);

    // At rest: the same in five reads in a row, longer than the URL takes to follow (500ms).
    // That time starts later where something cuts a smooth scroll short: the page stands
    // still at once, but only 200ms on does the onepager take the scroll to be over.
    $state = $read();
    $unchanged = 0;

    foreach (range(1, 60) as $attempt) {
        $page->wait(0.15);

        $next = $read();
        $unchanged = $next === $state ? $unchanged + 1 : 0;
        $state = $next;

        if ($unchanged === 4) {
            return $state;
        }
    }

    throw new RuntimeException('The onepager did not come to rest within 9 seconds: '.json_encode($state));
}

/** The visitor turns the mouse wheel over the page: input of their own, unlike a scroll by script. */
function wheelOnepager(AwaitableWebpage $page, int $pixels): void
{
    $guid = (fn (): string => $this->guid)->call($page->page());

    foreach ([['mouseMove', ['x' => 195, 'y' => 422]], ['mouseWheel', ['deltaX' => 0, 'deltaY' => $pixels]]] as [$method, $params]) {
        foreach (Client::instance()->execute($guid, $method, $params) as $message) {
            // Done once Playwright answers.
        }
    }
}

it('lands on a deep-linked section taller than the screen and keeps it active while the sections above it load', function (): void {
    $page = visitOnepager('/onepager/gallery', onepagerWithGallery());

    $state = onepagerAtRest($page);

    expect($state['loaded'])->toContain('/onepager/team')
        ->and($state['active'])->toBe('/onepager/gallery')
        ->and($state['url'])->toBe('/onepager/gallery')
        ->and($state['title'])->toBe('Gallery')
        // Below the header, where the deep link put it: the team section above it grew
        // past its placeholder without moving it.
        ->and($state['sections']['/onepager/gallery']['top'])->toBe(OnepagerFixture::HEADER_HEIGHT);

    $page->assertNoJavaScriptErrors();
});

it('holds a deep-linked section in place when a section above grows in a frame the page scrolls in without the visitor', function (): void {
    $page = visitOnepager('/onepager/contact', onepagerWithGallery());

    $state = onepagerAtRest($page);

    expect($state['loaded'])->toContain('/onepager/gallery')
        ->and($state['sections']['/onepager/contact']['top'])->toBe(OnepagerFixture::HEADER_HEIGHT);

    // In one go, as the browser's scroll anchoring or a drift correction lands while a
    // section above grows (a picture arriving, a section loading): the scroll is handled
    // before the growth is corrected, and must not take the push for the visitor's doing.
    $page->script(<<<'JS'
        (() => {
            document.querySelector('[data-path="/onepager/gallery"] .content').style.height = '2400px';
            window.scrollBy(0, 1);
        })()
    JS);

    $state = onepagerAtRest($page);

    expect($state['active'])->toBe('/onepager/contact')
        ->and($state['sections']['/onepager/contact']['top'])->toBe(OnepagerFixture::HEADER_HEIGHT);
});

it('keeps a section taller than the screen active while the visitor reads on, and moves on once the next one covers the middle of the screen', function (): void {
    $page = visitOnepager('/onepager/gallery', onepagerWithGallery());

    $state = onepagerAtRest($page);

    // The visitor scrolls until the gallery ends 100px below the middle of the screen.
    wheelOnepager($page, $state['sections']['/onepager/gallery']['bottom'] - ($state['middle'] + 100));

    $state = onepagerAtRest($page);
    $gallery = $state['sections']['/onepager/gallery'];
    $contact = $state['sections']['/onepager/contact'];
    $centreToMiddle = fn (array $section): float => abs(($section['top'] + $section['bottom']) / 2 - $state['middle']);

    // The contact section's centre is nearer the middle by now, but the gallery is still
    // what the visitor reads.
    expect($gallery['bottom'])->toBeGreaterThan($state['middle'])
        ->and($centreToMiddle($contact))->toBeLessThan($centreToMiddle($gallery))
        ->and($state['active'])->toBe('/onepager/gallery');

    // On until the gallery ends 100px above the middle: the contact section covers it.
    wheelOnepager($page, 200);

    $state = onepagerAtRest($page);

    expect($state['sections']['/onepager/contact']['top'])->toBeLessThan($state['middle'])
        ->and($state['active'])->toBe('/onepager/contact')
        ->and($state['url'])->toBe('/onepager/contact');
});

it('hands a deep-linked section over when a script scrolls the page on, as the visitor would', function (): void {
    $page = visitOnepager('/onepager/gallery', onepagerWithGallery());

    onepagerAtRest($page);

    // A section well above the screen grows meanwhile. In Chromium the browser's scroll
    // anchoring keeps the page where it is, and that scroll is nobody scrolling on.
    $page->script("document.querySelector('[data-path=\"/onepager/services\"]').firstElementChild.style.height = '1600px'");

    $state = onepagerAtRest($page);

    expect($state['active'])->toBe('/onepager/gallery')
        ->and($state['sections']['/onepager/gallery']['top'])->toBe(OnepagerFixture::HEADER_HEIGHT);

    // No input of the visitor's: an app's own code, or a browser test, scrolls the page
    // until the gallery ends 100px above the middle of the screen.
    $page->script('window.scrollBy(0, '.($state['sections']['/onepager/gallery']['bottom'] - ($state['middle'] - 100)).')');

    $state = onepagerAtRest($page);

    expect($state['sections']['/onepager/contact']['top'])->toBeLessThan($state['middle'])
        ->and($state['active'])->toBe('/onepager/contact')
        ->and($state['url'])->toBe('/onepager/contact');
});

it('keeps a section a menu link scrolled to active until the page is scrolled on, even one shorter than half the screen', function (): void {
    $page = visitOnepager('/onepager/intro', [
        '/onepager/intro' => 700,
        '/onepager/services' => 900,
        '/onepager/legal' => 250,
        '/onepager/team' => 1100,
        '/onepager/contact' => 1000,
    ], preloaded: true);

    onepagerAtRest($page);

    $page->click('.site-header a[href="/onepager/legal"]');

    $state = onepagerAtRest($page);

    // Right below the header, the team section covering the middle of the screen under
    // it: the visitor asked for the legal section, and it is what the page names.
    expect($state['sections']['/onepager/legal']['top'])->toBe(OnepagerFixture::HEADER_HEIGHT)
        ->and($state['sections']['/onepager/team']['top'])->toBeLessThan($state['middle'])
        ->and($state['active'])->toBe('/onepager/legal')
        ->and($state['url'])->toBe('/onepager/legal');

    // Scrolled on from there by a script, the page names what is read again.
    $page->script('window.scrollBy(0, 300)');

    expect(onepagerAtRest($page)['active'])->toBe('/onepager/team');
});

/**
 * Sections in the height of their content, all of them there from the start: what moves
 * during a scroll is up to the test.
 *
 * @return array<string, int>
 */
function onepagerToScrollThrough(): array
{
    return [
        '/onepager/intro' => 700,
        '/onepager/services' => 700,
        '/onepager/team' => 700,
        '/onepager/gallery' => 700,
        '/onepager/reviews' => 700,
        '/onepager/pricing' => 700,
        '/onepager/faq' => 700,
        '/onepager/jobs' => 700,
        '/onepager/contact' => 1000,
    ];
}

/** Runs `$script` at the first scroll event from now on: once a smooth scroll is under way. */
function onFirstScroll(AwaitableWebpage $page, string $script): void
{
    $page->script("window.addEventListener('scroll', () => { {$script} }, { once: true })");
}

it('lands a menu link on its section when a section it scrolls past grows on the way', function (): void {
    $page = visitOnepager('/onepager/intro', onepagerToScrollThrough(), preloaded: true);

    onepagerAtRest($page);

    // As a section loading on the way does: the contact section moves further down than
    // the browser's smooth scroll was aimed at.
    onFirstScroll($page, "document.querySelector('[data-path=\"/onepager/faq\"] .content').style.height = '1500px'");
    $page->script("window.scrolledTo = []; window.addEventListener('scroll', () => window.scrolledTo.push(window.scrollY), { passive: true })");

    $page->click('.site-header a[href="/onepager/contact"]');

    $state = onepagerAtRest($page);

    expect($state['sections']['/onepager/contact']['top'])->toBe(OnepagerFixture::HEADER_HEIGHT)
        ->and($state['active'])->toBe('/onepager/contact')
        ->and($state['url'])->toBe('/onepager/contact')
        // It got there smoothly, not with a jump after a scroll that ended short of it.
        ->and($page->script('Math.abs(scrolledTo.at(-1) - scrolledTo.at(-2))'))->toBeLessThan(100);
});

it('lands a menu link up the page when the section below its target arrives as the scroll sets off', function (): void {
    // The section above the target takes its time: arriving at once, it would move the
    // target, which aims the scroll anew.
    $page = visitOnepager('/onepager/contact', onepagerToScrollThrough(), delays: ['/onepager/intro' => 1000]);

    expect(onepagerAtRest($page)['loaded'])->not->toContain('/onepager/team');

    // The target's neighbours load as the scroll sets off. The one below it lies between
    // the target and the screen: as it grows, the browser's scroll anchoring would keep
    // the screen on what it shows by scrolling the page along — which in WebKit ends a
    // smooth scroll yet to take its first step, thousands of pixels short of a target
    // that did not move.
    $page->click('.site-header a[href="/onepager/services"]');

    waitForOnepager($page, "document.querySelector('[data-path=\"/onepager/intro\"]').dataset.loaded === 'true'");
    $state = onepagerAtRest($page);

    expect($state['sections']['/onepager/services']['top'])->toBe(OnepagerFixture::HEADER_HEIGHT)
        ->and($state['active'])->toBe('/onepager/services')
        ->and($state['url'])->toBe('/onepager/services');
});

it('lands a menu link on its section when the page changes its layout by a pixel with every scroll', function (): void {
    $page = visitOnepager('/onepager/gallery', onepagerToScrollThrough(), preloaded: true);

    onepagerAtRest($page);

    // An app's own scroll-driven behavior nudging the layout above the target back and
    // forth: noise, not a target that moved — aimed anew at each frame, the smooth scroll
    // would start over on every one of them and never get there.
    $page->script(<<<'JS'
        (() => {
            const services = document.querySelector('[data-path="/onepager/services"] .content');
            window.addEventListener('scroll', () => {
                services.style.height = (services.offsetHeight === 700 ? 701 : 700) + 'px';
            }, { passive: true });
        })()
    JS);

    $page->click('.site-header a[href="/onepager/contact"]');

    $state = onepagerAtRest($page);

    expect(abs($state['sections']['/onepager/contact']['top'] - OnepagerFixture::HEADER_HEIGHT))->toBeLessThanOrEqual(1)
        ->and($state['active'])->toBe('/onepager/contact')
        ->and($state['url'])->toBe('/onepager/contact');
});

it('keeps a deep-linked section active when the visitor taps the page without scrolling', function (): void {
    $page = visitOnepager('/onepager/legal', [
        '/onepager/intro' => 700,
        '/onepager/services' => 900,
        '/onepager/legal' => 250,
        '/onepager/team' => 1100,
        '/onepager/contact' => 1000,
    ], preloaded: true);

    expect(onepagerAtRest($page)['sections']['/onepager/legal']['top'])->toBe(OnepagerFixture::HEADER_HEIGHT);

    // A tap that scrolls nothing (a notice's button, say), and a while later a section
    // above grows and the page is scrolled to hold the legal section where it is.
    $page->click('[data-path="/onepager/legal"] h2');
    $page->wait(0.5);
    $page->script("document.querySelector('[data-path=\"/onepager/services\"] .content').style.height = '1500px'");

    $state = onepagerAtRest($page);

    expect($state['sections']['/onepager/legal']['top'])->toBe(OnepagerFixture::HEADER_HEIGHT)
        ->and($state['sections']['/onepager/team']['top'])->toBeLessThan($state['middle'])
        ->and($state['active'])->toBe('/onepager/legal')
        ->and($state['url'])->toBe('/onepager/legal');
});

it('names the section on screen while a menu link scrolls, and its target once there', function (): void {
    $page = visitOnepager('/onepager/intro', onepagerToScrollThrough(), preloaded: true);

    onepagerAtRest($page);

    // An app's viewport hooks (scroll hints, a fading logo) read the active section on
    // every frame of the scroll: the section passing by, not one far below.
    onFirstScroll($page, 'window.activeOnTheWay = Alpine.$data(document.getElementById("site-onepager")).activePath');

    $page->click('.site-header a[href="/onepager/contact"]');

    $state = onepagerAtRest($page);

    expect($page->script('window.activeOnTheWay'))->toBe('/onepager/intro')
        ->and($state['active'])->toBe('/onepager/contact')
        ->and($state['url'])->toBe('/onepager/contact');
});

it('follows the last menu link when an earlier one is still waiting for its section', function (): void {
    // The FAQ section takes its time to arrive; the visitor picks Contact meanwhile.
    $page = visitOnepager('/onepager/intro', onepagerToScrollThrough(), delays: ['/onepager/faq' => 800]);

    expect(onepagerAtRest($page)['loaded'])->not->toContain('/onepager/faq');

    $page->click('.site-header a[href="/onepager/faq"]');
    $page->click('.site-header a[href="/onepager/contact"]');
    $page->wait(1);

    $state = onepagerAtRest($page);

    expect($state['sections']['/onepager/contact']['top'])->toBe(OnepagerFixture::HEADER_HEIGHT)
        ->and($state['active'])->toBe('/onepager/contact')
        ->and($state['url'])->toBe('/onepager/contact');
});

it('lands a link to an anchor on the anchor when its section is still on its way', function (): void {
    $page = visitOnepager('/onepager/intro', [
        '/onepager/intro' => 700,
        '/onepager/services' => 900,
        '/onepager/team' => 700,
        '/onepager/contact' => 1000,
    ], anchors: ['/onepager/services' => ['prices' => 600]], delays: ['/onepager/services' => 1500]);

    // The section after the opening one loads at once, as its neighbour, and takes its time.
    $services = 'document.querySelector(\'[data-path="/onepager/services"]\')';
    waitForOnepager($page, $services.".dataset.loading === 'true'");

    $page->click('.site-header a[href="/onepager/services#prices"]');

    waitForOnepager($page, $services.".dataset.loaded === 'true'");
    $state = onepagerAtRest($page);

    expect($page->script("Math.round(document.getElementById('prices').getBoundingClientRect().top)"))
        ->toBe($page->script("import('/onepager-js/navigation-shared').then((runtime) => runtime.HEADER_OFFSET)"))
        ->and($state['active'])->toBe('/onepager/services')
        ->and($state['url'])->toBe('/onepager/services');

    $page->assertNoJavaScriptErrors();
});

it('names the section on screen when something else stops a menu link short of its target', function (): void {
    $page = visitOnepager('/onepager/intro', onepagerToScrollThrough(), preloaded: true);

    onepagerAtRest($page);

    // Another scroll of the page (a script, a focus) ends the smooth one on the spot.
    onFirstScroll($page, 'window.scrollBy(0, 1)');

    $page->click('.site-header a[href="/onepager/contact"]');

    $state = onepagerAtRest($page);

    expect($state['sections']['/onepager/contact']['top'])->toBeGreaterThan($state['middle'])
        ->and($state['active'])->not->toBe('/onepager/contact')
        ->and($state['url'])->toBe($state['active']);
});

it('makes the first section active at the very top of a page with less than half a screen to scroll', function (): void {
    $page = visitOnepager('/onepager/contact', [
        '/onepager/intro' => 100,
        '/onepager/contact' => 600,
    ], preloaded: true);

    onepagerAtRest($page);

    wheelOnepager($page, -1000);

    $state = onepagerAtRest($page);

    expect($state['scrollY'])->toBe(0)
        ->and($state['active'])->toBe('/onepager/intro');
});

it('hands a deep-linked section over to a script scroll after the header above it changed its height', function (): void {
    $page = visitOnepager('/onepager/gallery', onepagerWithGallery(), preloaded: true);

    onepagerAtRest($page);

    // Not a section: the header takes more room, and the browser's scroll anchoring
    // keeps the page where it was — which is nobody scrolling on.
    $page->script("document.querySelector('.site-header').style.height = '80px'");

    $state = onepagerAtRest($page);

    $page->script('window.scrollBy(0, '.($state['sections']['/onepager/gallery']['bottom'] - ($state['middle'] - 100)).')');

    expect(onepagerAtRest($page)['active'])->toBe('/onepager/contact');
});

it('switches between sections one screen tall where it always did: halfway through the gap between them', function (): void {
    $page = visitOnepager('/onepager/services', [
        '/onepager/intro' => 300,
        '/onepager/services' => 300,
        '/onepager/team' => 300,
        '/onepager/contact' => 300,
    ], screenTall: true);

    $halfway = fn (array $state): int => $state['sections']['/onepager/services']['bottom'] + 16;

    $state = onepagerAtRest($page);

    wheelOnepager($page, $halfway($state) - ($state['middle'] + 20));

    $state = onepagerAtRest($page);

    expect($halfway($state))->toBe($state['middle'] + 20)
        ->and($state['active'])->toBe('/onepager/services');

    wheelOnepager($page, 40);

    $state = onepagerAtRest($page);

    expect($halfway($state))->toBe($state['middle'] - 20)
        ->and($state['active'])->toBe('/onepager/team');
});

it('makes a first and a last section shorter than half a screen active at the very top and the very end of the page', function (): void {
    $page = visitOnepager('/onepager/services', [
        '/onepager/intro' => 250,
        '/onepager/services' => 1200,
        '/onepager/team' => 1200,
        '/onepager/legal' => 150,
    ], preloaded: true);

    onepagerAtRest($page);

    wheelOnepager($page, -10000);

    $state = onepagerAtRest($page);

    expect($state['scrollY'])->toBe(0)
        ->and($state['active'])->toBe('/onepager/intro');

    wheelOnepager($page, 10000);

    $state = onepagerAtRest($page);

    expect($state['sections']['/onepager/legal']['bottom'])->toBe(2 * $state['middle'] - OnepagerFixture::FOOTER_HEIGHT)
        ->and($state['active'])->toBe('/onepager/legal');
});

/** The visitor presses Tab once; what holds focus afterwards. */
function tabOnepager(AwaitableWebpage $page): string
{
    // Safari leaves links out of the tab order unless the visitor holds Option or turned
    // "Press Tab to highlight each item" on; WebKit does the same here.
    $modifier = Playwright::defaultBrowserType() === BrowserType::SAFARI ? 'Alt' : null;

    if ($modifier !== null) {
        $page->page()->keyDown($modifier);
    }

    $page->page()->keyDown('Tab');
    $page->page()->keyUp('Tab');

    if ($modifier !== null) {
        $page->page()->keyUp($modifier);
    }

    return $page->script(<<<'JS'
        (() => {
            const element = document.activeElement;

            return element === document.body ? '(body)' : element.closest('.onepager-section')?.dataset.path ?? element.textContent.trim();
        })()
    JS);
}

it('starts the tab order at the header on a page opened at its first section', function (): void {
    // Chromium moves the starting point of sequential focus navigation to whatever
    // scrollIntoView() scrolled to. The opening jump scrolled to the first section even
    // where it already was, and the first Tab skipped the header and its menu.
    $page = visitOnepager('/onepager/intro', onepagerWithGallery());

    onepagerAtRest($page);

    expect(tabOnepager($page))->toBe('Intro');
});

it('follows the visitor down from a page opened at its first section', function (): void {
    // Opened where its first section already sits, the opening jump scrolls nothing. It
    // still holds that section as a jump does, or no scroll ended the hold: URL and active
    // section stayed on the first section however far the visitor scrolled.
    $page = visitOnepager('/onepager/intro', onepagerWithGallery());

    onepagerAtRest($page);

    wheelOnepager($page, 1500);

    $state = onepagerAtRest($page);

    expect($state['active'])->not->toBe('/onepager/intro')
        ->and($state['url'])->toBe($state['active']);
});

it('keeps keyboard focus in a section that loads while focus sits on its placeholder', function (): void {
    // Tall sections ahead keep the team and contact placeholders out of reach of the
    // loading observer until the visitor gets there; contact takes its time to arrive.
    $page = visitOnepager('/onepager/intro', [
        '/onepager/intro' => 1500,
        '/onepager/services' => 1500,
        '/onepager/team' => 600,
        '/onepager/contact' => 600,
    ], delays: ['/onepager/team' => 600, '/onepager/contact' => 5000]);

    onepagerAtRest($page);

    // Focus on the placeholder's link, as a visitor tabbing down the page reaches it
    // before the section has arrived.
    $page->script("document.querySelector('[data-path=\"/onepager/team\"] a').focus()");

    waitForOnepager($page, "document.querySelector('[data-path=\"/onepager/team\"]').dataset.loaded === 'true'");

    expect($page->script('document.activeElement.closest(".onepager-section")?.dataset.path ?? "(body)"'))->toBe('/onepager/team')
        // On from the section, not from the top of the page: to the next placeholder.
        ->and(tabOnepager($page))->toBe('/onepager/contact');
});
