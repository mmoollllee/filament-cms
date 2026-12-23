<?php

/**
 * Contact links that SpamprotectHtml protected — `href="#"`, the address encrypted in
 * `data-spamprotect-token` — open their address in a section the onepager loads after
 * the page as well. The script of laravel-spamprotect binds the links it finds at
 * DOMContentLoaded and nothing later, so a phone button in such a section did nothing.
 */

use Illuminate\Support\Facades\File;
use Mmoollllee\Cms\Support\SpamprotectHtml;
use Mmoollllee\Cms\Tests\Fixtures\Onepager\OnepagerFixture;
use Pest\Browser\Api\AwaitableWebpage;

const CONTACT_LINK = 'a[data-spamprotect-token]';

/**
 * The directive @spamprotectKey writes the key into the compiled shell, and Blade leaves that
 * as it is until the shell itself changes. So each test compiles the shell with its own key
 * and takes the copy away again: the next test, or the next run, would open its links with
 * the wrong key.
 */
function removeCompiledShell(): void
{
    File::delete(app('blade.compiler')->getCompiledPath(OnepagerFixture::SHELL));
}

beforeEach(fn () => removeCompiledShell());
afterEach(fn () => removeCompiledShell());

/** The onepager opened at its first section, the protected phone link in the second, still to load. */
function visitOnepagerWithContactLink(): AwaitableWebpage
{
    app()->instance(OnepagerFixture::class, new OnepagerFixture(
        ['/onepager/intro' => 300, '/onepager/contact' => 400],
        html: ['/onepager/contact' => SpamprotectHtml::protectEmails('<p><a href="tel:+4970012345" class="btn">Anrufen</a></p>')],
    ));

    $page = visit('/onepager/intro', ['viewport' => ['width' => 390, 'height' => 844]])->assertPathIs('/onepager/intro');

    waitForContactLink($page, "document.querySelector('[data-path=\"/onepager/contact\"]').dataset.loaded === 'true'");

    expect($page->script("document.querySelector('".CONTACT_LINK."').getAttribute('href')"))->toBe('#');

    return $page;
}

/** Waits until `$condition`, a JavaScript expression, holds on the page. */
function waitForContactLink(AwaitableWebpage $page, string $condition): void
{
    foreach (range(1, 100) as $attempt) {
        if ($page->script($condition) === true) {
            return;
        }

        $page->wait(0.05);
    }

    throw new RuntimeException('Waited 5 seconds in vain for: '.$condition);
}

it('reveals the address of a link in a section loaded later once it is pointed at or focused', function (string $approach) {
    $page = visitOnepagerWithContactLink();

    $approach === 'pointer'
        ? $page->hover(CONTACT_LINK)
        : $page->script("document.querySelector('".CONTACT_LINK."').focus()");

    waitForContactLink($page, "document.querySelector('".CONTACT_LINK."').getAttribute('href') === 'tel:+4970012345'");

    $page->assertNoJavaScriptErrors();
})->with(['pointer', 'keyboard focus']);

it('opens the address of a link in a section loaded later on a click that comes first', function () {
    $page = visitOnepagerWithContactLink();

    // A click without a pointer over the link first, as a script or assistive technology sends it.
    $page->script("document.querySelector('".CONTACT_LINK."').click()");

    waitForContactLink($page, "document.querySelector('".CONTACT_LINK."').getAttribute('href') === 'tel:+4970012345'");

    $page->assertPathIs('/onepager/intro')
        ->assertNoJavaScriptErrors();
});

it('opens the address of a link before Alpine has arrived', function () {
    // Apps load Alpine in a chunk of its own, after the bundle with the runtime.
    app()->instance(OnepagerFixture::class, new OnepagerFixture(
        ['/onepager/contact' => 400],
        html: ['/onepager/contact' => SpamprotectHtml::protectEmails('<p><a href="tel:+4970012345" class="btn">Anrufen</a></p>')],
        alpine: false,
    ));

    $page = visit('/onepager/contact')->assertPathIs('/onepager/contact');

    expect($page->script('window.Alpine === undefined'))->toBeTrue();

    $page->script("document.querySelector('".CONTACT_LINK."').click()");

    waitForContactLink($page, "document.querySelector('".CONTACT_LINK."').getAttribute('href') === 'tel:+4970012345'");

    $page->assertNoJavaScriptErrors();
});

it('opens the address of a link protected with an empty key', function () {
    // SPAMPROTECT_KEY is empty in a new app until someone sets it, and the server encrypts
    // with the empty key until then.
    config(['spamprotect.key' => '']);

    $page = visitOnepagerWithContactLink();

    expect($page->script("document.getElementById('spamprotect-key').dataset.spamprotectToken"))->toBe('');

    $page->script("document.querySelector('".CONTACT_LINK."').focus()");

    waitForContactLink($page, "document.querySelector('".CONTACT_LINK."').getAttribute('href') === 'tel:+4970012345'");

    $page->assertNoJavaScriptErrors();
});

it('leaves a link to the laravel-spamprotect script that bound it', function (string $marker) {
    $page = visitOnepagerWithContactLink();

    // The marker that script sets on a link it bound: its click handler opens the
    // address, a second one here would open it twice.
    $page->script("document.querySelector('".CONTACT_LINK."').setAttribute('{$marker}', 'true')");
    $page->script("document.querySelector('".CONTACT_LINK."').click()");
    $page->wait(0.5);

    expect($page->script("document.querySelector('".CONTACT_LINK."').getAttribute('href')"))->toBe('#');
})->with(['v3' => 'data-spamprotect-clickevent', 'v2 and copies of it' => 'data-spamprotectclickevent']);
