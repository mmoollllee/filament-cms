<?php

/**
 * A panel page Safari restores from its back/forward cache loads anew. Safari keeps the
 * panel's pages there despite Livewire's Cache-Control: no-store, and restoring one it
 * empties every autocomplete="off" input without a default value — the page title among
 * them. Playwright's browsers keep no such cache, so the tests send the event Safari fires
 * when it restores a page: `pageshow` with `persisted`.
 */

use Illuminate\Foundation\Testing\RefreshDatabase;
use Workbench\App\Models\Tenant;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Tenant::factory()->create(['primary_domain' => '127.0.0.1']);
});

it('loads a panel page anew that the browser restored from its back/forward cache', function (): void {
    $page = visit('/panel/login')->assertPathIs('/panel/login');

    $page->script('window.__restored = true');
    $page->script("window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true }))");

    foreach (range(1, 100) as $attempt) {
        if ($page->script('window.__restored === undefined') === true) {
            break;
        }

        $page->wait(0.05);
    }

    expect($page->script('window.__restored === undefined'))->toBeTrue();

    $page->assertPathIs('/panel/login')->assertNoJavaScriptErrors();
});

it('leaves a panel page alone that the browser loaded itself', function (): void {
    $page = visit('/panel/login')->assertPathIs('/panel/login');

    $page->script('window.__loaded = true');
    $page->script("window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: false }))");
    $page->wait(0.5);

    expect($page->script('window.__loaded'))->toBeTrue();

    $page->assertNoJavaScriptErrors();
});
