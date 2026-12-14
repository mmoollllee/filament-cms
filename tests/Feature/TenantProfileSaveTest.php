<?php

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mmoollllee\Cms\Filament\Pages\Tenancy\EditTenantProfilePage;

/**
 * What the tenant settings page writes back. handleRecordUpdate() keeps only
 * the columns tenantFields() lists, so a field the form shows but the list
 * leaves out renders, validates and saves without an error — and its value
 * never reaches the database.
 */
it('saves the favicon picked on the settings page', function () {
    Storage::fake('public');
    $tenant = actingAsMarketingPanelAdmin();
    $favicon = makeLibraryImage($tenant, 'fixtures/favicon.png');

    Livewire::test(EditTenantProfilePage::class)
        ->fillForm(['favicon_path' => (string) $favicon->getKey()])
        ->call('save')
        ->assertHasNoFormErrors();

    expect((string) $tenant->fresh()->favicon_path)->toBe((string) $favicon->getKey());
});

it('saves every field the settings page shows', function () {
    // A superadmin sees every conditional field: the domain, the spam
    // questions (the workbench tenant uses HasSpamQuestions) and the Umami tab
    // (filami is a dev dependency here).
    actingAsMarketingPanelAdmin();
    $page = Livewire::test(EditTenantProfilePage::class)->instance();

    $shownColumns = collect($page->form->getFlatFields())
        ->keys()
        // A repeater's item fields are stored in the repeater's own column.
        ->map(fn (string $statePath): string => Str::before($statePath, '.'))
        ->unique()
        ->all();

    expect((new ReflectionMethod($page, 'tenantFields'))->invoke($page))->toContain(...$shownColumns);
});
