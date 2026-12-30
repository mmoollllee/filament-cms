<?php

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Once;
use Livewire\Livewire;
use Mmoollllee\Cms\Enums\TenantVisibility;
use Mmoollllee\Cms\Filament\Pages\Tenancy\RegisterTenantPage;
use Mmoollllee\Cms\Support\Tenancy\CurrentTenant;
use Workbench\App\Models\Tenant;

/*
 * Creating a site ("Website anlegen", superadmins only). Its times follow the app
 * (APP_TIMEZONE), so the form asks for no timezone of its own.
 */

it('creates a site without asking for a timezone', function () {
    actingAsMarketingPanelAdmin();

    Livewire::test(RegisterTenantPage::class)
        ->assertFormFieldDoesNotExist('timezone')
        ->fillForm([
            'name' => 'Neue Site',
            'site_key' => 'neue-site',
            'primary_domain' => 'neue-site.test',
            'visibility' => TenantVisibility::Public->value,
            'default_locale' => 'de',
        ])
        ->call('register')
        ->assertHasNoFormErrors();

    expect(Tenant::query()->where('primary_domain', 'neue-site.test')->exists())->toBeTrue();
});

it('shows what a new site uses where a field stays empty, and saves it empty', function () {
    actingAsMarketingPanelAdmin()->update(['brand_name' => 'Main brand', 'brand_claim' => 'Main claim']);
    // The branding source is memoized; read it again with the values stored above.
    Once::flush();
    // Not the default of the column, which is "de" as well.
    app()->setLocale('fr');

    $page = Livewire::test(RegisterTenantPage::class)
        ->fillForm(['name' => 'Neue Site', 'site_key' => 'neue-site', 'primary_domain' => 'neue-site.test']);
    $fields = $page->instance()->form->getFlatFields();

    expect($fields['visibility']->getPlaceholder())->toBe('Öffentlich')
        // The browser's own select shows a placeholder like a chosen option.
        ->and($fields['visibility']->isNative())->toBeFalse()
        ->and($fields['brand_name']->getPlaceholder())->toBe('Main brand')
        ->and($fields['brand_claim']->getPlaceholder())->toBe('Main claim')
        ->and($fields['default_locale']->getPlaceholder())->toBe('fr')
        // Marked as values that apply: in the text fields the right arrow key takes them over.
        ->and(fieldsWithFallback($page))->toBe(['brand_claim', 'brand_name', 'default_locale', 'visibility']);

    $page->assertSchemaStateSet(['visibility' => null, 'brand_name' => null, 'brand_claim' => null, 'default_locale' => null])
        ->call('register')
        ->assertHasNoFormErrors();

    $site = Tenant::query()->where('primary_domain', 'neue-site.test')->sole();

    expect($site)
        ->brand_name->toBeNull()
        ->brand_claim->toBeNull()
        ->default_locale->toBeNull()
        // Who may see the site is stored in any case.
        ->visibility->toBe(TenantVisibility::Public)
        ->and($site->displayName())->toBe('Main brand')
        ->and($site->resolvedBrandClaim())->toBe('Main claim');
});

it('keeps the visibility that was chosen for a new site', function () {
    actingAsMarketingPanelAdmin();

    Livewire::test(RegisterTenantPage::class)
        ->fillForm(['name' => 'Neue Site', 'site_key' => 'neue-site', 'primary_domain' => 'neue-site.test', 'visibility' => TenantVisibility::Members->value])
        ->call('register')
        ->assertHasNoFormErrors();

    expect(Tenant::query()->where('primary_domain', 'neue-site.test')->sole()->visibility)->toBe(TenantVisibility::Members);
});

it('shows the name of a new site as its display name where there is no main site to inherit from', function () {
    actingAsMarketingPanelAdmin();
    // Configured, but gone.
    config(['cms.default_branding_tenant_id' => 999999]);
    Once::flush();

    $page = Livewire::test(RegisterTenantPage::class)
        ->fillForm(['name' => 'Neue Site', 'site_key' => 'neue-site', 'primary_domain' => 'neue-site.test']);

    expect($page->instance()->form->getFlatFields()['brand_name']->getPlaceholder())->toBe('Neue Site')
        // The placeholder follows the name, so that field has to report its change.
        ->and($page->instance()->form->getFlatFields()['name']->isLiveOnBlur())->toBeTrue()
        ->and(fieldsWithFallback($page))->toContain('brand_name')->not->toContain('brand_claim');

    $page->call('register')->assertHasNoFormErrors();

    expect(Tenant::query()->where('primary_domain', 'neue-site.test')->sole())
        ->brand_name->toBeNull()
        ->displayName()->toBe('Neue Site');
});

it('writes a site without a language of its own in the language of the app', function (?string $own, string $lang) {
    config(['app.locale' => 'fr']);
    app()->setLocale('fr');
    app(CurrentTenant::class)->set(Tenant::factory()->create(['default_locale' => $own]));

    expect(Blade::render('<x-site.layout><p>Impressum</p></x-site.layout>'))->toContain('<html lang="'.$lang.'">')
        ->and(Blade::render('<x-cms::mail>Hallo</x-cms::mail>'))->toContain('lang="'.$lang.'"');
})->with([
    'none' => [null, 'fr'],
    'its own' => ['it', 'it'],
]);
