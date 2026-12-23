<?php

use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\Repeater;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Mmoollllee\Cms\Contracts\Tenant as TenantContract;
use Mmoollllee\Cms\Filament\Forms\BlockBuilder;
use Mmoollllee\Cms\Filament\Forms\MediaField;
use Mmoollllee\Cms\Filament\Resources\Contents\Pages\EditContent;
use Mmoollllee\Cms\Support\Content\Blocks\BaseBuilderBlock;
use Mmoollllee\Cms\Support\Content\Blocks\BuilderBlockRegistry;
use Mmoollllee\Cms\Support\Content\Blocks\media\MediaBlock;
use Workbench\App\Models\Content;
use Workbench\App\Models\Tenant;

/*
 * The browser holds the state a block's preview is drawn from, so an editor can put
 * any item id there. A preview may only show what the block's own fields would take:
 * a picker finds the files of the site the panel is on, no other's — whose URL would
 * give away the random directory a private library hides them in.
 */

beforeEach(function () {
    Storage::fake('public');
    Queue::fake();

    $this->tenant = actingAsMarketingPanelUser('editor-a@example.test');
    $this->own = makeLibraryImage($this->tenant, 'fixtures/own.png');
    $this->foreign = makeLibraryImage(Tenant::where('site_key', 'acme')->firstOrFail(), 'fixtures/foreign.png');
});

dataset('references', [
    'item id' => [fn ($item) => $item->getKey()],
    'item id as a string' => [fn ($item) => (string) $item->getKey()],
    'item id in an array' => [fn ($item) => [$item->getKey()]],
    'picker key' => [fn ($item) => pickerKey($item)],
]);

/** The edit form of a page whose only section holds this one block. */
function editBlock(Tenant $tenant, string $type, array $data): Testable
{
    $page = Content::factory()->for($tenant)->create([
        'blocks' => sectionWith([['type' => $type, 'data' => $data]]),
    ]);

    return Livewire::test(EditContent::class, ['record' => $page->getKey()])->assertOk();
}

/** Where the form holds that block's data. */
function editedBlockPath(Testable $editor): string
{
    $section = array_key_first($editor->get('data.blocks'));
    $block = array_key_first($editor->get("data.blocks.{$section}.data.blocks"));

    return "data.blocks.{$section}.data.blocks.{$block}.data";
}

function expectNothingOf($item, Testable $editor): void
{
    $path = itemMedia($item)->getPathRelativeToRoot();

    $editor->assertOk()
        ->assertDontSeeHtml(basename($path))
        ->assertDontSeeHtml(basename(dirname($path)));
}

/** Registers a block of the app's own under `$key`. */
function registerPreviewTestBlock(string $key, Closure $make): void
{
    app(BuilderBlockRegistry::class)->register(new class($key, $make) extends BaseBuilderBlock
    {
        public function __construct(private string $blockKey, private Closure $makeBlock) {}

        public function key(): string
        {
            return $this->blockKey;
        }

        public function make(?TenantContract $tenant): Block
        {
            return ($this->makeBlock)($tenant);
        }
    });
}

it('previews the site\'s own file, stored or just picked', function (Closure $reference) {
    $editor = editBlock($this->tenant, 'media', ['media_path' => $this->own->getKey()])
        ->assertSeeHtml('own.png');

    $path = editedBlockPath($editor);

    $editor->set("{$path}.media_path", null)
        ->assertSee('Kein Medium ausgewählt')
        ->set("{$path}.media_path", $reference($this->own))
        ->assertSeeHtml('own.png');
})->with('references');

it('never previews another site\'s file, whatever the browser sends', function (Closure $reference) {
    $editor = editBlock($this->tenant, 'media', ['media_path' => $this->own->getKey()]);

    $editor->set(editedBlockPath($editor).'.media_path', $reference($this->foreign))
        ->assertSee('Kein Medium ausgewählt');

    expectNothingOf($this->foreign, $editor);
})->with('references');

it('never previews another site\'s file as a video\'s poster', function (Closure $reference) {
    $video = makeLibraryFile($this->tenant, 'clip.mp4', cmsVideoBytes('mp4'));
    $editor = editBlock($this->tenant, 'media', ['media_path' => $video->getKey(), 'poster_path' => $this->own->getKey()])
        ->assertSeeHtml('own.png');

    $editor->set(editedBlockPath($editor).'.poster_path', $reference($this->foreign))
        ->assertSeeHtml('clip.mp4');

    expectNothingOf($this->foreign, $editor);
})->with('references');

it('never previews another site\'s file in an app\'s own block, however deep its field sits', function (Closure $reference) {
    View::addNamespace('block-previews', dirname(__DIR__).'/Fixtures/BlockPreviews');
    registerPreviewTestBlock('gallery', fn (): Block => Block::make('gallery')
        ->preview('block-previews::gallery')
        ->schema([Repeater::make('images')->schema([MediaField::image('image')])]));

    $editor = editBlock($this->tenant, 'gallery', ['images' => [['image' => $this->own->getKey()]]])
        ->assertSeeHtml('own.png');

    $images = editedBlockPath($editor).'.images';

    $editor->set($images.'.'.array_key_first($editor->get($images)).'.image', $reference($this->foreign));

    expectNothingOf($this->foreign, $editor);
})->with('references');

it('never previews another site\'s file in a builder with interactive previews', function (Closure $reference) {
    registerPreviewTestBlock('cards', fn (?TenantContract $tenant): Block => Block::make('cards')->schema([
        BlockBuilder::make('cards', $tenant, [(new MediaBlock)->make($tenant)])->blockPreviews(areInteractive: true),
    ]));

    $editor = editBlock($this->tenant, 'cards', ['cards' => [mediaBlock($this->own->getKey())]])
        ->assertSeeHtml('fi-interactive')
        ->assertSeeHtml('own.png');

    $cards = editedBlockPath($editor).'.cards';

    $editor->set($cards.'.'.array_key_first($editor->get($cards)).'.data.media_path', $reference($this->foreign));

    expectNothingOf($this->foreign, $editor);
})->with('references');

it('never previews another site\'s file inside rich text', function (Closure $reference) {
    $image = fn ($item): string => '<p>Text</p><img src="x" data-id="'.$item.'">';
    $editor = editBlock($this->tenant, 'text', ['content' => $image($this->own->getKey())])
        ->assertSeeHtml('own.png');

    $editor->set(editedBlockPath($editor).'.content', $image($reference($this->foreign)));

    expectNothingOf($this->foreign, $editor);
})->with([
    'item id' => [fn ($item) => $item->getKey()],
    'picker key' => [fn ($item) => pickerKey($item)],
]);

it('keeps showing stored media of another site on the page itself', function () {
    // Content may show what a site inherits; only the editor's unsaved state is held to the fields.
    $html = view('blocks::media.media', ['data' => ['media_path' => $this->foreign->getKey()]])->render();

    expect($html)->toContain('foreign.png');
});
