<?php

use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Mmoollllee\Cms\Enums\TenantVisibility;
use Mmoollllee\Cms\Filament\Pages\Tenancy\EditTenantProfilePage;
use Mmoollllee\Cms\Support\CacheKeys;
use Mmoollllee\Cms\Support\ModelCache;
use Workbench\App\Models\Tenant;

/**
 * Opening a site to the public, or closing it to members only, from the tenant
 * settings page. A site is deployed and filled before it goes live, and opening
 * it at go-live must not need a shell: the field decides who sees the whole site,
 * so the tests pin who may change it, that the forever-cached host lookup lets go
 * of the old state, and that a crafted request cannot write it.
 */
it('lets a superadmin close the site to members only', function () {
    $tenant = actingAsMarketingPanelAdmin();

    Livewire::test(EditTenantProfilePage::class)
        ->fillForm(['visibility' => TenantVisibility::Members->value])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($tenant->refresh()->visibility)->toBe(TenantVisibility::Members);
});

it('lets a tenant admin open the site again', function () {
    $tenant = actingAsMarketingPanelUser('admin-a@example.test');
    $tenant->update(['visibility' => TenantVisibility::Members]);

    Livewire::test(EditTenantProfilePage::class)
        ->assertSchemaStateSet(['visibility' => TenantVisibility::Members->value])
        ->fillForm(['visibility' => TenantVisibility::Public->value])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($tenant->refresh()->visibility)->toBe(TenantVisibility::Public);
});

it('refreshes the cached host lookup when the visibility changes', function () {
    $tenant = actingAsMarketingPanelAdmin();
    $tenant->update(['visibility' => TenantVisibility::Members]);

    // Warm the lookup the way a guest's request does: it holds the tenant closed.
    // A save that left it alone would keep answering guests with a 403.
    Cache::forever(CacheKeys::tenantDomain($tenant->primary_domain), ModelCache::pack($tenant->refresh()));

    Livewire::test(EditTenantProfilePage::class)
        ->fillForm(['visibility' => TenantVisibility::Public->value])
        ->call('save')
        ->assertHasNoFormErrors();

    $cached = ModelCache::unpack(Tenant::class, Cache::get(CacheKeys::tenantDomain($tenant->primary_domain)));

    expect($cached?->visibility)->toBe(TenantVisibility::Public);
});

it('shows the visibility to an admin of the site and hides it from an editor', function () {
    actingAsMarketingPanelUser('admin-a@example.test');
    Livewire::test(EditTenantProfilePage::class)->assertFormFieldIsVisible('visibility');

    switchToMarketingPanelUser('editor-a@example.test');
    Livewire::test(EditTenantProfilePage::class)->assertFormFieldIsHidden('visibility');
});

it('keeps the visibility out of an editor\'s reach', function () {
    $tenant = actingAsMarketingPanelUser('editor-a@example.test');

    // Straight at the Livewire state, past the form: the section is hidden, so
    // its field is not dehydrated, and the tenantFields() allow-list would drop it
    // too. Either guard alone holds this test; the one above pins the first.
    Livewire::test(EditTenantProfilePage::class)
        ->assertSuccessful()
        ->set('data.visibility', TenantVisibility::Archived->value)
        ->call('save');

    expect($tenant->refresh()->visibility)->toBe(TenantVisibility::Public);
});

it('rejects a value that is not a visibility', function () {
    $tenant = actingAsMarketingPanelAdmin();

    Livewire::test(EditTenantProfilePage::class)
        ->fillForm(['visibility' => 'geheim'])
        ->call('save')
        ->assertHasFormErrors(['visibility']);

    expect($tenant->refresh()->visibility)->toBe(TenantVisibility::Public);
});

it('asks an admin of the site, or a superadmin, to change the visibility', function (string $email, bool $allowed) {
    $tenant = actingAsMarketingPanelUser($email);

    expect(auth()->user()->can('changeVisibility', $tenant))->toBe($allowed);
})->with([
    'superadmin' => ['admin@example.test', true],
    'admin of the site' => ['admin-a@example.test', true],
    'editor of the site' => ['editor-a@example.test', false],
    'admin of another site' => ['admin-b@example.test', false],
]);
