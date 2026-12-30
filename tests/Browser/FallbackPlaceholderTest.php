<?php

/**
 * An empty field shows the value that applies as its placeholder: a default or an inherited one
 * (`fallbackPlaceholder()` of mmoollllee/filament-fallback-placeholder). The right arrow key
 * takes it over; the package tests the key itself. Here: the pages of the panel that show such
 * a value save what was taken over and typed on, and show it again in a field that was emptied.
 */

use Illuminate\Foundation\Testing\RefreshDatabase;
use Mmoollllee\Cms\Models\Redirect;
use Pest\Browser\Api\AwaitableWebpage;
use Workbench\App\Models\Tenant;

uses(RefreshDatabase::class);

/** Waits until `$condition`, a JavaScript expression, holds on the page. */
function waitForField(AwaitableWebpage $page, string $condition): void
{
    foreach (range(1, 200) as $attempt) {
        if ($page->script($condition) === true) {
            return;
        }

        $page->wait(0.05);
    }

    throw new RuntimeException('Waited 10 seconds in vain for: '.$condition);
}

it('saves what was taken over from the main site and typed on, and shows its value again in a field that was emptied', function (): void {
    actingAsMarketingPanelAdmin()->update([
        // The test server answers for the site that inherits.
        'primary_domain' => 'main.example.test',
        'brand_name' => 'Handwerk Muster',
        'primary_color' => '#112233',
        'contact_email' => 'info@handwerk.test',
        'city' => 'Ulm',
        'default_seo_description' => 'Seit 1987',
    ]);
    $site = Tenant::where('site_key', 'acme')->firstOrFail();
    $site->update([
        'primary_domain' => '127.0.0.1',
        'brand_name' => null,
        'primary_color' => null,
        'contact_email' => null,
        'city' => 'Neu-Ulm',
        'default_seo_description' => null,
    ]);

    $page = visit('/panel/profile')->assertPathIs('/panel/profile');
    // Filament loads the color picker after the page: until then nothing takes over what is typed there.
    waitForField($page, "document.querySelector('[id=\"form.primary_color\"]')?._x_model !== undefined");

    $page->keys('[id="form.brand_name"]', ['ArrowRight', ' ', '2']);
    $page->keys('[id="form.primary_color"]', 'ArrowRight');
    expect($page->script("document.querySelector('.fi-fo-color-picker-preview').style.backgroundColor"))->toBe('rgb(17, 34, 51)');

    $page->click('[role="tab"] >> text="Kontakt"');
    $page->keys('[id="form.contact_email"]', ['ArrowRight', 'x']);
    $page->clear('[id="form.city"]');
    expect($page->script("document.querySelector('[id=\"form.city\"]:placeholder-shown')?.placeholder"))->toBe('Ulm');

    $page->click('[role="tab"] >> text="SEO & Social Media"');
    $page->keys('[id="form.default_seo_description"]', ['ArrowRight', '!']);

    $page->script('Livewire.interceptMessage(({ message, onFinish }) => onFinish(() => { window.isSaved ||= JSON.stringify(message.calls).includes(\'"save"\') })) && null');
    $page->click('button:visible >> text="Speichern" >> nth=0');
    waitForField($page, 'window.isSaved');

    expect($site->refresh())
        ->brand_name->toBe('Handwerk Muster 2')
        ->primary_color->toBe('#112233')
        ->contact_email->toBe('info@handwerk.testx')
        ->city->toBeNull()
        ->default_seo_description->toBe('Seit 1987!');

    $page->assertNoJavaScriptErrors();
});

it('shows the option that applies in place of the chosen one as soon as a select is cleared', function (): void {
    $redirect = Redirect::factory()->for(actingAsMarketingPanelAdmin())->create(['status_code' => 302]);
    $page = visit('/panel/redirects/'.$redirect->getKey().'/edit')->assertPathIs('/panel/redirects/'.$redirect->getKey().'/edit');
    // The select of the target is empty: only the one of the status can be cleared.
    waitForField($page, "document.querySelector('.fi-select-input-value-label')?.textContent === '302 – Temporär'");

    $page->click('.fi-select-input-value-remove-btn');
    waitForField($page, "[...document.querySelectorAll('.fi-select-input-placeholder')].some((shown) => shown.textContent === '301 – Dauerhaft')");

    expect($page->script("document.querySelector('.fi-select-input-value-label')"))->toBeNull();

    $page->click('button:visible >> text="Speichern" >> nth=0')->assertSee('Gespeichert');

    expect($redirect->refresh()->status_code)->toBeNull();

    $page->assertNoJavaScriptErrors();
});
