<?php

use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Mmoollllee\Cms\Cms;
use Mmoollllee\Cms\Filament\Resources\Contents\Pages\EditContent;
use Mmoollllee\Cms\Support\Content\Blocks\BaseBuilderBlock;
use RalphJSmit\Filament\Explore\Enums\FileType;
use RalphJSmit\Filament\MediaLibrary\FilamentMediaLibrary;
use Workbench\App\Models\Content;
use Workbench\App\Models\Tenant;

/*
 * A section's background image is picked in the block options, but it is the section's
 * form that saves it — and that form holds whatever the browser sent. It has to take
 * the files the picker offers and no others: a stored id is rendered on the page
 * without asking whose file it is.
 */

beforeEach(function () {
    Storage::fake('public');
    Queue::fake();

    $this->tenant = actingAsMarketingPanelUser('editor-a@example.test');
});

function foreignBackground()
{
    return makeLibraryImage(Tenant::where('site_key', 'acme')->firstOrFail(), 'fixtures/foreign.png');
}

/** A page with a single section, holding a text and this background. */
function pageWithBackground(Tenant $tenant, mixed $background = null): Content
{
    return Content::factory()->for($tenant)->create([
        'blocks' => [['type' => 'section', 'data' => [
            'title' => 'Sektion',
            'background_image' => $background,
            'blocks' => [['type' => 'text', 'data' => ['content' => '<p>Text</p>']]],
        ]]],
    ]);
}

function editSections(Content $page): Testable
{
    return Livewire::test(EditContent::class, ['record' => $page->getKey()])->assertOk();
}

/** What the page stores for its first section's background. */
function storedBackground(Content $page): mixed
{
    return $page->fresh()->blocks[0]['data']['background_image'] ?? null;
}

it('never saves another site\'s file as a section\'s background, whatever the browser sends', function (Closure $reference) {
    $page = pageWithBackground($this->tenant, makeLibraryImage($this->tenant)->getKey());
    $editor = editSections($page);
    $section = array_key_first($editor->get('data.blocks'));

    $editor->set("data.blocks.{$section}.data.background_image", $reference(foreignBackground()))
        ->call('save')
        ->assertHasNoFormErrors();

    // Empty rather than null: a list the browser sent stays one, without the file.
    expect(storedBackground($page))->toBeEmpty()
        ->and($page->fresh()->blocks[0]['data']['title'])->toBe('Sektion')
        ->and($page->fresh()->blocks[0]['data']['blocks'])->toHaveCount(1);
})->with([
    'item id' => [fn ($item) => $item->getKey()],
    'item id as a string' => [fn ($item) => (string) $item->getKey()],
    'item id in an array' => [fn ($item) => [$item->getKey()]],
    'picker key' => [fn ($item) => pickerKey($item)],
]);

it('pastes a section with the site\'s own background, without another site\'s', function () {
    $own = makeLibraryImage($this->tenant);
    $page = pageWithBackground($this->tenant);
    $editor = editSections($page);

    // Copied in the browser, a section carries what its form holds: the picker's key.
    foreach (['Eigene' => $own, 'Fremde' => foreignBackground()] as $title => $item) {
        $editor->callAction(TestAction::make(BaseBuilderBlock::PASTE_ACTION)->schemaComponent('blocks')->arguments([
            'pasted' => ['type' => 'section', 'data' => ['title' => $title, 'background_image' => pickerKey($item), 'blocks' => []]],
        ]));
    }

    $editor->call('save')->assertHasNoFormErrors();

    $backgrounds = collect($page->fresh()->blocks)->pluck('data.background_image', 'data.title');

    expect($backgrounds->keys()->all())->toBe(['Sektion', 'Eigene', 'Fremde'])
        ->and($backgrounds['Eigene'])->toEqual($own->getKey())
        ->and($backgrounds['Fremde'])->toBeNull();
});

it('saves the background picked in the block options and keeps it from then on', function () {
    $own = makeLibraryImage($this->tenant);
    $page = pageWithBackground($this->tenant);
    $editor = editSections($page);
    $options = TestAction::make('blockOptions')->schemaComponent('blocks')->arguments(['item' => array_key_first($editor->get('data.blocks'))]);

    $editor->mountAction($options)
        ->fillForm(['background_image' => $own->getKey()])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertSee('Hintergrundbild')
        ->call('save')
        ->assertHasNoFormErrors();

    expect(storedBackground($page))->toEqual($own->getKey());

    // Untouched, it survives the next save and is what the options open with.
    $editor = editSections($page);
    $options = TestAction::make('blockOptions')->schemaComponent('blocks')->arguments(['item' => array_key_first($editor->get('data.blocks'))]);

    $editor->call('save')->assertHasNoFormErrors();
    expect(storedBackground($page))->toEqual($own->getKey());

    $editor->mountAction($options)->callMountedAction()->call('save')->assertHasNoFormErrors();
    expect(storedBackground($page))->toEqual($own->getKey());
});

it('saves the page without a background that was deleted before the save', function () {
    // The delete protection knows saved pages only. The section's form does not show the
    // field: an error on it would stop the save without a word.
    $own = makeLibraryImage($this->tenant);
    $page = pageWithBackground($this->tenant);
    $editor = editSections($page);
    $options = TestAction::make('blockOptions')->schemaComponent('blocks')->arguments(['item' => array_key_first($editor->get('data.blocks'))]);

    $editor->mountAction($options)
        ->fillForm(['background_image' => $own->getKey()])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    // Through the driver, which keeps what it found for the length of a request.
    $library = FilamentMediaLibrary::get()->getDriver();
    $library->deleteFile($library->findFile(FileType::File, (string) $own->getKey()));

    $editor->call('save')->assertHasNoFormErrors();

    expect(storedBackground($page))->toBeNull();
});

it('keeps an uploaded background where the media library is switched off', function () {
    Cms::disableMediaLibrary();
    Storage::disk('public')->put('tenants/marketing/content-blocks/bg.png', cmsTestPngBytes());

    $page = pageWithBackground($this->tenant, 'tenants/marketing/content-blocks/bg.png');
    $editor = editSections($page)->assertSee('Hintergrundbild');
    $options = TestAction::make('blockOptions')->schemaComponent('blocks')->arguments(['item' => array_key_first($editor->get('data.blocks'))]);

    $editor->call('save')->assertHasNoFormErrors();
    expect(storedBackground($page))->toBe('tenants/marketing/content-blocks/bg.png');

    $editor->mountAction($options)->callMountedAction()->call('save')->assertHasNoFormErrors();
    expect(storedBackground($page))->toBe('tenants/marketing/content-blocks/bg.png');
});
