<?php

use Illuminate\Support\Facades\Blade;
use Mmoollllee\Cms\Support\Tenancy\CurrentTenant;
use Workbench\App\Models\Tenant;

/**
 * <x-cms::site.menu-panel>: the menu the burger opens, a modal dialog at full
 * height that follows `menuOpen` of the shell's Alpine scope. Apps extend it
 * through its slots instead of copying it.
 */
beforeEach(function () {
    app(CurrentTenant::class)->set(Tenant::factory()->create([
        'primary_domain' => 'localhost',
        'site_key' => 'default',
    ]));
});

it('opens as a modal dialog with the flyout entries, which leave opening and sizing to it', function () {
    $html = Blade::render('<x-cms::site.menu-panel :section-links="$links" :legal-links="$legal" />', [
        'links' => [['href' => '/kontakt', 'path' => '/kontakt', 'label' => 'Kontakt']],
        'legal' => [['href' => '/impressum', 'path' => '/impressum', 'label' => 'Impressum']],
    ]);

    expect($html)
        ->toContain('<dialog')
        ->toContain('id="site-menu"')
        ->toContain('$el.showModal()')
        ->toContain('x-on:close="closeMenu()"')
        ->toContain('href="/kontakt"')
        ->toContain('href="/impressum"')
        // Embedded, the flyout neither shows itself nor takes the screen's height.
        ->not->toContain('x-show="menuOpen"')
        ->not->toContain('h-screen');
});

it('takes a brand, a menu and a footer of the app instead of its own', function () {
    $html = Blade::render(<<<'BLADE'
        <x-cms::site.menu-panel id="praxis-menu" class="praxis-panel">
            <x-slot:brand><span>Praxis</span></x-slot:brand>
            <a href="/eigene-seite">Eigene Seite</a>
            <x-slot:footer><a href="tel:+49123">0123</a></x-slot:footer>
        </x-cms::site.menu-panel>
        BLADE);

    expect($html)
        ->toContain('id="praxis-menu"')
        ->toContain('praxis-panel')
        ->toContain('<span>Praxis</span>')
        ->toContain('href="/eigene-seite"')
        ->toContain('menu-panel__footer')
        ->toContain('href="tel:+49123"')
        ->not->toContain('flyout-btn');
});

it('leaves the tenant logo alone where a brand of the app replaces it', function () {
    // Resolving the logo reads the branding tenant from the database: a header with a
    // brand of its own renders without it.
    $tenant = new class extends Tenant
    {
        public function resolvedMainLogoUrl(): ?string
        {
            throw new LogicException('The menu panel resolved the tenant logo.');
        }
    };

    $html = Blade::render('<x-cms::site.menu-panel :tenant="$tenant"><x-slot:brand><span>Praxis</span></x-slot:brand></x-cms::site.menu-panel>', [
        'tenant' => $tenant,
    ]);

    expect($html)->toContain('<span>Praxis</span>');
});
