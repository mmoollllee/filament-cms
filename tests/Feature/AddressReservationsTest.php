<?php

/*
 * The content engine asks AddressReservations, not the redirect subsystem, what
 * holds an address and what a rename leaves behind. Without the site layer's
 * redirects (NoAddressReservations) nothing is held and a rename leaves nothing.
 */

use Livewire\Livewire;
use Mmoollllee\Cms\Contracts\AddressReservations;
use Mmoollllee\Cms\Filament\Resources\Contents\Pages\EditContent;
use Mmoollllee\Cms\Models\Redirect;
use Mmoollllee\Cms\Support\Routing\ContentRenameRedirects;
use Mmoollllee\Cms\Support\Routing\NoAddressReservations;
use Workbench\App\Models\Content;

it('answers with the redirects while the site layer is installed', function () {
    expect(app(AddressReservations::class))->toBeInstanceOf(ContentRenameRedirects::class);
});

it('renames a page without leaving an address behind when nothing reserves addresses', function () {
    $tenant = actingAsMarketingPanelAdmin();
    app()->bind(AddressReservations::class, NoAddressReservations::class);
    $page = Content::create(['tenant_id' => $tenant->id, 'content_type' => 'default.page', 'title' => 'Ratgeber', 'path' => '/ratgeber']);
    Redirect::query()->create(['tenant_id' => $tenant->id, 'from_path' => '/hilfe', 'to_url' => '/kontakt', 'status_code' => 301, 'is_active' => true]);

    Livewire::test(EditContent::class, ['record' => $page->getRouteKey()])
        ->fillForm(['path' => '/hilfe'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->fresh()->path)->toBe('/hilfe')
        ->and(Redirect::query()->where('from_path', '/ratgeber')->exists())->toBeFalse();
});
