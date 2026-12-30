<?php

use Filament\Facades\Filament;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Once;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Mmoollllee\Cms\Cms;
use Mmoollllee\Cms\Filament\Pages\Tenancy\EditTenantProfilePage;
use Mmoollllee\Cms\Support\Tenancy\CurrentTenant;
use Workbench\App\Models\Tenant;

/*
 * An empty field of the settings page shows what the site uses without it. The
 * placeholder is in the page from the start and comes into view as soon as the
 * field is emptied, before anything is saved, so it must never be the value the
 * field itself has stored.
 */

/** The settings page of a site that has the given values stored. */
function settingsPageOf(string $siteKey, array $stored): Testable
{
    actingAsMarketingPanelAdmin();

    $tenant = Tenant::where('site_key', $siteKey)->firstOrFail();
    $tenant->update($stored);

    // The branding source is memoized; read it again with the values stored above.
    Once::flush();

    Filament::setTenant($tenant);
    app(CurrentTenant::class)->set($tenant);

    return Livewire::test(EditTenantProfilePage::class);
}

function settingsPlaceholder(Testable $page, string $field): ?string
{
    return $page->instance()->form->getFlatFields()[$field]->getPlaceholder();
}

/** @return list<string> The images the previews of inherited values show. */
function previewedImages(Testable $page): array
{
    preg_match_all('#<img src="([^"]+)" alt="" class="h-full w-auto max-w-full object-contain">#', $page->html(), $matches);

    return $matches[1];
}

dataset('inheriting fields', [
    'brand_name' => ['brand_name', 'Own value'],
    'brand_claim' => ['brand_claim', 'Own value'],
    'primary_color' => ['primary_color', '#123456'],
    'company_name' => ['company_name', 'Own value'],
    'legal_name' => ['legal_name', 'Own value'],
    'contact_email' => ['contact_email', 'own@example.test'],
    'contact_phone' => ['contact_phone', '0123 456'],
    'street' => ['street', 'Own value'],
    'postal_code' => ['postal_code', '12345'],
    'city' => ['city', 'Own value'],
    'country' => ['country', 'Own value'],
    'default_seo_title' => ['default_seo_title', 'Own value'],
    'default_seo_description' => ['default_seo_description', 'Own value'],
]);

it('shows the value of the main site as the placeholder of a field with its own value', function (string $field, string $own) {
    $page = settingsPageOf('acme', [$field => $own]);
    $inherited = Tenant::where('site_key', 'marketing')->firstOrFail()->getAttribute($field);

    expect($inherited)->not->toBeEmpty()
        ->and(settingsPlaceholder($page, $field))->toBe($inherited);
})->with('inheriting fields');

it('does not offer the main site its own value as the placeholder', function (string $field, string $own) {
    $page = settingsPageOf('marketing', [
        'name' => 'Site name',
        'brand_name' => 'Brand',
        'brand_claim' => 'Claim',
        $field => $own,
    ]);

    expect(settingsPlaceholder($page, $field))->toBe(match ($field) {
        'brand_name' => 'Site name',
        'company_name' => 'Brand',
        'default_seo_title' => 'Brand – Claim',
        'primary_color' => Tenant::DEFAULT_PRIMARY_COLOR,
        // Nothing applies: the package shows no placeholder then.
        default => null,
    });
})->with('inheriting fields');

const INHERITING_FIELDS = [
    'brand_claim', 'brand_name', 'city', 'company_name', 'contact_email', 'contact_phone', 'country',
    'default_seo_description', 'default_seo_title', 'legal_name', 'postal_code', 'primary_color', 'street',
];

it('covers every field whose placeholder follows the stored values', function () {
    expect(fieldsWithFallback(settingsPageOf('acme', [])))->toBe(INHERITING_FIELDS);
});

it('offers no placeholder for a value the main site has none of either', function () {
    expect(fieldsWithFallback(settingsPageOf('marketing', ['brand_claim' => null, 'legal_name' => null, 'city' => null])))
        ->not->toContain('brand_claim')->not->toContain('legal_name')->not->toContain('city');
});

it('saves an emptied field empty and goes on showing the value of the main site', function () {
    $page = settingsPageOf('acme', [
        ...array_fill_keys(INHERITING_FIELDS, 'Own value'),
        'contact_email' => 'own@example.test',
        'primary_color' => '#123456',
    ]);
    $site = $page->instance()->tenant;

    $page->fillForm(array_fill_keys(INHERITING_FIELDS, null))->call('save')->assertHasNoFormErrors();

    expect($site->refresh()->only(INHERITING_FIELDS))->toBe(array_fill_keys(INHERITING_FIELDS, null));

    $reopened = Livewire::test(EditTenantProfilePage::class);
    $main = Tenant::where('site_key', 'marketing')->firstOrFail();

    foreach (INHERITING_FIELDS as $field) {
        expect(settingsPlaceholder($reopened, $field))->toBe($main->getAttribute($field));
    }
});

it('leaves the color of the main site empty and shows the default one', function () {
    $page = settingsPageOf('marketing', ['primary_color' => null])
        ->assertSchemaStateSet(['primary_color' => null])
        ->assertSeeHtml('background-color: '.Tenant::DEFAULT_PRIMARY_COLOR)
        ->assertSee('Standardfarbe');

    expect(settingsPlaceholder($page, 'primary_color'))->toBe(Tenant::DEFAULT_PRIMARY_COLOR);

    $page->call('save')->assertHasNoFormErrors();

    expect($page->instance()->tenant->refresh()->primary_color)->toBeNull();
});

it('shows the configured Umami server as the one that applies, and the website id as an example', function () {
    config(['filami.url' => 'https://a.example.test']);
    $page = settingsPageOf('acme', ['umami_url' => 'https://own.example.test']);

    expect(settingsPlaceholder($page, 'umami_url'))->toBe('https://a.example.test')
        ->and(settingsPlaceholder($page, 'umami_website_id'))->toStartWith('z. B. ')
        ->and(fieldsWithFallback($page))->toContain('umami_url')->not->toContain('umami_website_id');

    config(['filami.url' => null]);

    expect(settingsPlaceholder($page, 'umami_url'))->toBeNull();
});

it('previews the color of the main site once the own one is cleared', function () {
    settingsPageOf('acme', ['primary_color' => '#123456'])
        ->fillForm(['primary_color' => null])
        ->assertSeeHtml('background-color: #d97706')
        ->assertDontSeeHtml('background-color: #123456');
});

it('previews the social links of the main site once the own ones are removed', function () {
    settingsPageOf('acme', ['social_links' => [['network' => 'linkedin', 'url' => 'https://linkedin.com/own']]])
        ->fillForm(['social_links' => []])
        ->assertSee('LinkedIn: https://linkedin.com')
        ->assertDontSee('https://linkedin.com/own');
});

it('previews no social links for the main site once its own ones are removed', function () {
    settingsPageOf('marketing', ['social_links' => [['network' => 'linkedin', 'url' => 'https://linkedin.com/own']]])
        ->fillForm(['social_links' => []])
        ->assertDontSee('https://linkedin.com/own');
});

it('does not preview the own image of the main site once it is cleared', function (string $field) {
    // An SVG, as the e-mail logo falls back to the stored main logo unless it is one.
    settingsPageOf('marketing', [$field => 'branding/own-image.svg'])
        ->fillForm([$field => null])
        ->assertDontSeeHtml('branding/own-image.svg');
})->with(['logo_path', 'secondary_logo_path', 'favicon_path', 'default_og_image_path']);

it('previews the logo the e-mails of the main site fall back to', function () {
    Storage::fake('public');
    $tenant = settingsPageOf('marketing', [])->instance()->tenant;
    $tenant->update([
        'logo_path' => (string) makeLibraryImage($tenant, 'fixtures/logo.png')->getKey(),
        'mail_logo_path' => (string) makeLibraryImage($tenant, 'fixtures/mail.png')->getKey(),
    ]);
    $page = Livewire::test(EditTenantProfilePage::class);

    expect(previewedImages($page))->toBe([])
        ->and(previewedImages($page->fillForm(['mail_logo_path' => null])))
        ->toHaveCount(1)->each->toContain('/logo.png');
});

it('previews the image of the main site for a site without its own', function () {
    $page = settingsPageOf('acme', ['favicon_path' => 'branding/own-favicon.png']);
    Tenant::where('site_key', 'marketing')->firstOrFail()->update(['favicon_path' => 'branding/main-favicon.png']);
    Once::flush();

    $page->fillForm(['favicon_path' => null])
        ->assertSeeHtml('branding/main-favicon.png')
        ->assertDontSeeHtml('branding/own-favicon.png');
});

/*
 * Some fields fall back to another field of the same form. Their placeholder follows
 * that field as it stands in the form, so the editor sees before saving what the site
 * will show.
 */

it('follows the unsaved display name and claim', function (array $entered, string $companyName, string $seoTitle) {
    $page = settingsPageOf('marketing', [
        'name' => 'Site name',
        'brand_name' => 'Brand',
        'brand_claim' => 'Claim',
        'company_name' => null,
        'default_seo_title' => null,
    ])->fillForm($entered);

    expect(settingsPlaceholder($page, 'company_name'))->toBe($companyName)
        ->and(settingsPlaceholder($page, 'default_seo_title'))->toBe($seoTitle);
})->with([
    'as stored' => [[], 'Brand', 'Brand – Claim'],
    'another display name' => [['brand_name' => 'New brand'], 'New brand', 'New brand – Claim'],
    'no display name' => [['brand_name' => ''], 'Site name', 'Site name – Claim'],
    'another claim' => [['brand_claim' => 'New claim'], 'Brand', 'Brand – New claim'],
    'no claim' => [['brand_claim' => null], 'Brand', 'Brand'],
]);

it('follows the unsaved name of the main site', function () {
    $page = settingsPageOf('marketing', ['name' => 'Site name', 'brand_name' => null]);

    expect(settingsPlaceholder($page, 'brand_name'))->toBe('Site name')
        ->and(settingsPlaceholder($page->fillForm(['name' => 'New name']), 'brand_name'))->toBe('New name');
});

it('keeps to the stored name while the required name is empty', function () {
    $page = settingsPageOf('marketing', ['name' => 'Site name', 'brand_name' => null])
        ->fillForm(['name' => null])
        ->assertSuccessful();

    expect(settingsPlaceholder($page, 'brand_name'))->toBe('Site name');
});

it('falls back to the main site once the own display name is cleared', function () {
    $page = settingsPageOf('acme', ['brand_name' => 'Own brand', 'brand_claim' => 'Own claim']);
    Tenant::where('site_key', 'marketing')->firstOrFail()->update(['brand_name' => 'Main brand', 'default_seo_title' => null]);
    Once::flush();

    expect(settingsPlaceholder($page->fillForm(['brand_name' => null]), 'default_seo_title'))->toBe('Main brand – Own claim');
});

it('previews the unsaved logo as the e-mail logo of the main site', function () {
    Storage::fake('public');
    $page = settingsPageOf('marketing', []);
    $logo = makeLibraryImage($page->instance()->tenant, 'fixtures/new-logo.png');

    expect(previewedImages($page))->toBe([])
        ->and(previewedImages($page->fillForm(['logo_path' => (string) $logo->getKey()])))
        ->toHaveCount(1)->each->toContain('new-logo.png')
        ->and(previewedImages($page->fillForm(['logo_path' => null])))->toBe([]);
});

it('previews no logo from the library of another site', function () {
    Storage::fake('public');
    $page = settingsPageOf('marketing', []);
    $foreign = makeLibraryImage(Tenant::where('site_key', 'acme')->firstOrFail(), 'fixtures/foreign.png');

    // The picker offers none, but the state comes from the browser.
    foreach ([(string) $foreign->getKey(), pickerKey($foreign)] as $state) {
        $page->set('data.logo_path', $state);

        expect(previewedImages($page))->toBe([]);
    }
});

it('previews the logo as the e-mail logo in classic upload mode', function () {
    Cms::disableMediaLibrary();
    Storage::fake('public');
    Storage::disk('public')->put('branding/logo.png', cmsTestPngBytes());
    $page = settingsPageOf('marketing', ['logo_path' => 'branding/logo.png']);

    expect(previewedImages($page))->toHaveCount(1)->each->toContain('branding/logo.png')
        ->and(previewedImages($page->fillForm(['logo_path' => []])))->toBe([]);
});

it('sends the fields others fall back to as soon as they change', function (string $field) {
    $page = settingsPageOf('marketing', []);

    expect($page->instance()->form->getFlatFields()[$field]->isLive()
        || $page->instance()->form->getFlatFields()[$field]->isLiveOnBlur())->toBeTrue();
})->with(['name', 'brand_name', 'brand_claim', 'logo_path']);

it('leaves the stored tenant alone while previewing unsaved values', function () {
    $page = settingsPageOf('marketing', ['brand_name' => 'Brand'])->fillForm(['brand_name' => 'New brand']);
    settingsPlaceholder($page, 'company_name');

    expect($page->instance()->tenant->isDirty())->toBeFalse()
        ->and($page->instance()->tenant->brand_name)->toBe('Brand');
});
