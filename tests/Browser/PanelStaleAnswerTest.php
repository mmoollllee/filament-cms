<?php

/**
 * On a slow connection, the panel keeps what was done on a page as well. Filament asks for
 * some things in parallel to the page's other calls — the files of an upload field, the
 * options of a select —, and with the answer Livewire takes over the page's state from when
 * the call left, whether or not something newer arrived since. A late answer so undid what
 * had happened meanwhile: a dialog vanished, or it stayed on screen and submitting it closed
 * it without saving or saying so; a deleted block was still there after saving; the next save
 * was refused, or wrote back the values from before the last one. And while such a call is the
 * oldest one under way, the page's other calls no longer wait for each other: a dialog opened
 * right after a field was left closed again with the answer to that field.
 *
 * stale-answer-guard.js of filament-cms-core keeps the newer state. It works around Livewire
 * and can go, with the last test here, once the others pass without it.
 */

use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Livewire\Attributes\Reactive;
use Livewire\Component;
use Livewire\Livewire;
use Mmoollllee\Cms\Cms;
use Mmoollllee\Cms\Filament\Resources\Contents\CatchAllContentResource;
use Pest\Browser\Api\AwaitableWebpage;
use RalphJSmit\Filament\MediaLibrary\Filament\Pages\MediaLibrary;
use RalphJSmit\Filament\MediaLibrary\Models\MediaLibraryFolder;
use Workbench\App\Models\Content;
use Workbench\App\Models\Tenant;

uses(RefreshDatabase::class);

const SECTION_GEAR = '[aria-label="Block-Optionen"] >> nth=0';

const TEXT_BLOCK_GEAR = '[aria-label="Block-Optionen"] >> nth=1';

/** A field of the dialog either gear opens. */
const BLOCK_ANCHOR_FIELD = '.fi-modal-window input[id$="anchor_id"]';

const BLOCK_DIALOG_IS_OPEN = "document.querySelector('".BLOCK_ANCHOR_FIELD."')?.checkVisibility()";

/** A select that asks for its options as it opens. */
const PARENT_SELECT = '[id="form.parent_id"]';

/** A field that sends nothing by itself: what is typed there goes along with the next call. */
const SUBTITLE_FIELD = '[id="form.payload.hero.subtitle"]';

/**
 * A page of the panel. What the server answers to `$lateCalls` arrives only once the test
 * lets it in ({@see letAnswerIn()}).
 */
function visitPanelPage(string $url, string ...$lateCalls): AwaitableWebpage
{
    // For the page after this one, ahead of its own scripts: an upload field asks as soon as it appears.
    $page = visit('/');
    $page->page()->context()->addInitScript('const lateCalls = '.json_encode($lateCalls).";\n".<<<'JS'
        const arrivals = new Map(lateCalls.map((call) => [call, Promise.withResolvers()]));
        const late = [];
        const waiting = [];
        const processed = [];
        const send = window.fetch;

        window.fetch = async (...request) => {
            const answer = await send(...request);
            // The calls themselves: in the page's state, sent along, the quotes are escaped. More
            // than one, where components of the page share the request.
            const calls = lateCalls.filter((name) => String(request[1]?.body).includes(`"${name}"`));

            late.push(...calls);
            await Promise.all(calls.map((call) => arrivals.get(call).promise));

            return answer;
        };

        document.addEventListener('livewire:init', () => {
            Livewire.interceptMessage(({ message, onFinish }) => {
                onFinish(() => processed.push(JSON.stringify(message.calls)));
            });
            Livewire.interceptAction(({ action }) => {
                action.isDeferred() && waiting.push(action.name);
            });
        });

        window.answers = {
            isLate: (call) => late.includes(call),
            // Not sent yet: Livewire holds it back until the call before it is answered.
            isWaitedFor: (call) => waiting.includes(call),
            letIn: (call) => arrivals.get(call).resolve(),
            count: (call) => processed.filter((calls) => calls.includes(`"${call}"`)).length,
            // All of them: a page has several upload fields.
            isIn: (call) => answers.count(call) >= Math.max(1, late.filter((held) => held === call).length),
        };
        JS);

    return $page->navigate(parse_url($url, PHP_URL_PATH));
}

/** The form of a page with a text block in a section, see {@see visitPanelPage()}. */
function visitContentForm(string ...$lateCalls): AwaitableWebpage
{
    $content = Content::factory()->for(actingAsMarketingPanelAdmin())->create([
        'title' => 'Über uns',
        'blocks' => sectionWith([['type' => 'text', 'data' => ['content' => '<p>Seit 1987.</p>']]]),
    ]);

    $form = visitPanelPage(CatchAllContentResource::getUrl('edit', ['record' => $content]), ...$lateCalls);

    // Filament loads the scripts of the builder and the select after the page: until then a click does nothing.
    waitForPanelPage($form, <<<'JS'
        Boolean(document.getElementById('form.parent_id')
            && document.querySelectorAll('[aria-label="Block-Optionen"]')[1]?._x_marker)
        JS);

    return $form;
}

/** Waits until `$condition`, a JavaScript expression, holds on the page. */
function waitForPanelPage(AwaitableWebpage $page, string $condition): void
{
    foreach (range(1, 200) as $attempt) {
        if ($page->script($condition) === true) {
            return;
        }

        $page->wait(0.05);
    }

    throw new RuntimeException('Waited 10 seconds in vain for: '.$condition);
}

/** Lets the held answer in and waits until Livewire is done with it. */
function letAnswerIn(AwaitableWebpage $page, string $call): void
{
    $page->script("answers.letIn('{$call}')");

    waitForPanelPage($page, "answers.isIn('{$call}')");
}

/** Presses the page's save button and waits for the answer. */
function savePanelPage(AwaitableWebpage $page, string $button): void
{
    $saves = $page->script("answers.count('save')");
    // The one on screen: the image editor of each upload field has a hidden one of the same name.
    $page->click("button:visible >> text=\"{$button}\" >> nth=0");

    waitForPanelPage($page, "answers.count('save') > {$saves}");
}

/** Enters the anchor in the open dialog and submits it. */
function submitBlockDialog(AwaitableWebpage $page, string $anchor): void
{
    waitForPanelPage($page, BLOCK_DIALOG_IS_OPEN);
    $page->type(BLOCK_ANCHOR_FIELD, $anchor)->press('Absenden');

    waitForPanelPage($page, "document.querySelector('".BLOCK_ANCHOR_FIELD."') === null");
}

/** Saves the page: the anchors and the subtitle it has then, if any. */
function savedContentForm(AwaitableWebpage $page): array
{
    savePanelPage($page, 'Änderungen anwenden');

    $content = Content::firstWhere('title', 'Über uns');

    return array_filter([
        'section' => data_get($content->blocks, '0.data.anchor_id'),
        'text' => data_get($content->blocks, '0.data.blocks.0.data.anchor_id'),
        'subtitle' => data_get($content->payload, 'hero.subtitle'),
    ]);
}

it('saves a dialog that opened before the files of an upload field arrived', function (): void {
    // Without the media library, whose picker asks for nothing in parallel.
    Cms::disableMediaLibrary();

    $page = visitContentForm('getUploadedFiles');
    waitForPanelPage($page, "answers.isLate('getUploadedFiles')");

    $page->click(TEXT_BLOCK_GEAR);
    waitForPanelPage($page, BLOCK_DIALOG_IS_OPEN);
    letAnswerIn($page, 'getUploadedFiles');
    submitBlockDialog($page, 'kontakt');

    expect(savedContentForm($page))->toBe(['text' => 'kontakt']);

    $page->assertNoJavaScriptErrors();
});

it('saves a dialog that opened before the options of a select arrived, and what was typed before', function (): void {
    $page = visitContentForm('getOptionsForJs');

    // What was typed goes along with the select's call, and Filament answers with the page's HTML.
    $page->type(SUBTITLE_FIELD, 'Handwerk')->click(PARENT_SELECT);
    waitForPanelPage($page, "answers.isLate('getOptionsForJs')");

    $page->click(TEXT_BLOCK_GEAR);
    waitForPanelPage($page, BLOCK_DIALOG_IS_OPEN);
    letAnswerIn($page, 'getOptionsForJs');
    submitBlockDialog($page, 'kontakt');

    expect(savedContentForm($page))->toBe(['text' => 'kontakt', 'subtitle' => 'Handwerk']);

    $page->assertNoJavaScriptErrors();
});

it('saves a dialog that was opening as a select asked for its options, and what was typed meanwhile', function (): void {
    $page = visitContentForm('blockOptions', 'getOptionsForJs');

    $page->click(TEXT_BLOCK_GEAR);
    waitForPanelPage($page, "answers.isLate('blockOptions')");
    $page->type(SUBTITLE_FIELD, 'Handwerk')->click(PARENT_SELECT);
    waitForPanelPage($page, "answers.isLate('getOptionsForJs')");

    letAnswerIn($page, 'blockOptions');
    waitForPanelPage($page, BLOCK_DIALOG_IS_OPEN);
    letAnswerIn($page, 'getOptionsForJs');
    submitBlockDialog($page, 'kontakt');

    expect(savedContentForm($page))->toBe(['text' => 'kontakt', 'subtitle' => 'Handwerk']);

    $page->assertNoJavaScriptErrors();
});

it('saves two dialogs, the second opened before the options of a select in the first arrived', function (): void {
    $page = visitContentForm('getOptionsForJs');

    $page->click(TEXT_BLOCK_GEAR);
    waitForPanelPage($page, "document.querySelector('.fi-modal-window .fi-select-input-btn')?.checkVisibility()");
    // What was typed goes along here as well, and Filament answers with the dialog's HTML.
    $page->type(BLOCK_ANCHOR_FIELD, 'text')->click('.fi-modal-window .fi-select-input-btn >> nth=0');
    waitForPanelPage($page, "answers.isLate('getOptionsForJs')");
    submitBlockDialog($page, 'kontakt');

    $page->click(SECTION_GEAR);
    waitForPanelPage($page, BLOCK_DIALOG_IS_OPEN);
    letAnswerIn($page, 'getOptionsForJs');
    // Still the section's dialog: the text block's offers no background image.
    expect($page->script("document.querySelector('".BLOCK_ANCHOR_FIELD."').closest('.fi-modal-window').innerText"))
        ->toContain('Hintergrundbild');
    submitBlockDialog($page, 'start');

    expect(savedContentForm($page))->toBe(['section' => 'start', 'text' => 'kontakt']);

    $page->assertNoJavaScriptErrors();
});

it('keeps a block deleted that went before the options of a select arrived', function (): void {
    $page = visitContentForm('getOptionsForJs');

    $page->click(PARENT_SELECT);
    waitForPanelPage($page, "answers.isLate('getOptionsForJs')");

    $page->click('.fi-fo-builder-item >> nth=1 >> [aria-label="Löschen"]');
    waitForPanelPage($page, "document.querySelectorAll('.fi-fo-builder-item').length === 1");
    letAnswerIn($page, 'getOptionsForJs');
    savePanelPage($page, 'Änderungen anwenden');

    expect(data_get(Content::firstWhere('title', 'Über uns')->blocks, '0.data.blocks'))->toBeEmpty();

    $page->assertNoJavaScriptErrors();
});

it('saves a page again, though the options of a select arrived after it was saved first', function (): void {
    $page = visitContentForm('getOptionsForJs');

    $page->click(PARENT_SELECT);
    waitForPanelPage($page, "answers.isLate('getOptionsForJs')");

    $page->type(SUBTITLE_FIELD, 'Handwerk');
    expect(savedContentForm($page))->toBe(['subtitle' => 'Handwerk']);
    letAnswerIn($page, 'getOptionsForJs');

    // The older state holds the page from before that save, which the editor takes for someone else's change.
    $page->type(SUBTITLE_FIELD, 'Handwerk seit 1987');
    expect(savedContentForm($page))->toBe(['subtitle' => 'Handwerk seit 1987']);

    $page->assertNoJavaScriptErrors();
});

it('saves the settings again, though the files of the logos arrived after they were saved first', function (): void {
    // The settings ask for nothing in parallel with the media library.
    Cms::disableMediaLibrary();

    $tenant = actingAsMarketingPanelAdmin();
    $page = visitPanelPage(filament()->getTenantProfileUrl(), 'getUploadedFiles');
    waitForPanelPage($page, "answers.isLate('getUploadedFiles')");

    $page->type('[id="form.brand_claim"]', 'Seit 1987');
    savePanelPage($page, 'Speichern');
    letAnswerIn($page, 'getUploadedFiles');

    // With the older state, this save would put the old claim back, or be refused.
    $page->type('[id="form.name"]', 'Handwerk Muster');
    savePanelPage($page, 'Speichern');

    expect($tenant->refresh())
        ->brand_claim->toBe('Seit 1987')
        ->name->toBe('Handwerk Muster');

    $page->assertNoJavaScriptErrors();
});

it('creates a folder in the media library, though the files of the upload dialog before it arrived late', function (): void {
    actingAsMarketingPanelAdmin();
    $page = visitPanelPage(MediaLibrary::getUrl(), 'getUploadedFiles');
    $name = '.fi-modal-window input[id$=".name"]';

    $page->click('text="Hochladen" >> nth=0');
    waitForPanelPage($page, "answers.isLate('getUploadedFiles')");
    // By key: the dialog's buttons are locked while a call is out.
    $page->keys('.fi-modal-window:visible', 'Escape');
    waitForPanelPage($page, "[...document.querySelectorAll('.fi-modal-window')].every((dialog) => ! dialog.checkVisibility())");

    $page->click('text="Ordner erstellen" >> nth=0');
    waitForPanelPage($page, "document.querySelector('{$name}')?.checkVisibility()");
    letAnswerIn($page, 'getUploadedFiles');
    $page->type($name, 'Baustellen')->keys($name, 'Enter');
    waitForPanelPage($page, "answers.isIn('callMountedAction')");

    expect(MediaLibraryFolder::query()->pluck('name')->all())->toContain('Baustellen');

    $page->assertNoJavaScriptErrors();
});

it('saves a dialog whose own answer the options of a select overtook, and what was typed meanwhile', function (): void {
    $page = visitContentForm('blockOptions');

    $page->click(TEXT_BLOCK_GEAR);
    waitForPanelPage($page, "answers.isLate('blockOptions')");
    // What was typed goes along with the select's call only: the dialog's answer knows nothing of it.
    $page->type(SUBTITLE_FIELD, 'Handwerk')->click(PARENT_SELECT);
    waitForPanelPage($page, "answers.isIn('getOptionsForJs')");

    letAnswerIn($page, 'blockOptions');
    submitBlockDialog($page, 'kontakt');

    expect(savedContentForm($page))->toBe(['text' => 'kontakt', 'subtitle' => 'Handwerk']);

    $page->assertNoJavaScriptErrors();
});

it('takes what was typed to the server once, though it went along with the call of a select', function (): void {
    $received = [];
    Livewire::listen('update', function (Component $component, string $path) use (&$received): void {
        $received[] = $path;
    });
    // Out all along, and no reason to hold on to the state: the calls of the upload fields, in
    // parallel as well, and one of the top bar, a component of its own.
    Cms::disableMediaLibrary();
    $page = visitContentForm('getUploadedFiles', '$refresh');
    $page->script('Livewire.first().$refresh() && null');
    waitForPanelPage($page, "answers.isLate('getUploadedFiles') && answers.isLate('\$refresh')");

    // A page that saves each change by itself does so with the select's call: a picture in a text would be stored twice.
    $page->type(SUBTITLE_FIELD, 'Handwerk')->click(PARENT_SELECT);
    waitForPanelPage($page, "answers.isIn('getOptionsForJs')");

    expect(savedContentForm($page))->toBe(['subtitle' => 'Handwerk'])
        ->and($received)->toBe(['data.payload.hero.subtitle']);

    $page->assertNoJavaScriptErrors();
});

it('shows the options of a select all the same, though something newer overtook them', function (): void {
    $page = visitContentForm('$commit', 'getOptionsForJs');

    // Leaving the title sends it, and the select asks before the answer to that is in.
    $page->type('[id="form.title"]', 'Handwerk')->click(PARENT_SELECT);
    waitForPanelPage($page, "answers.isLate('\$commit') && answers.isLate('getOptionsForJs')");
    letAnswerIn($page, '$commit');
    letAnswerIn($page, 'getOptionsForJs');

    waitForPanelPage($page, "[...document.querySelectorAll('[role=\"option\"]')].some((option) => option.checkVisibility())");

    $page->assertNoJavaScriptErrors();
});

it('saves a dialog opened right after the title was left, though a select was waiting for its options', function (): void {
    $page = visitContentForm('getOptionsForJs', '$commit');

    $page->click(PARENT_SELECT);
    waitForPanelPage($page, "answers.isLate('getOptionsForJs')");

    // Leaving the title sends it. Between that and the click lies what a mouse takes to come up.
    $page->type('[id="form.title"]', 'Handwerk')->script('document.activeElement.blur()');
    waitForPanelPage($page, "answers.isLate('\$commit')");
    $page->click(TEXT_BLOCK_GEAR);
    waitForPanelPage($page, "answers.isWaitedFor('mountAction') || answers.isIn('mountAction')");
    letAnswerIn($page, '$commit');
    submitBlockDialog($page, 'kontakt');
    savePanelPage($page, 'Änderungen anwenden');

    expect(data_get(Content::firstWhere('title', 'Handwerk')->blocks, '0.data.blocks.0.data.anchor_id'))->toBe('kontakt');

    $page->assertNoJavaScriptErrors();
});

it('keeps what was typed on in a field whose call shared its request with that of a select', function (): void {
    // On a page with a child bound to it, Livewire sends what leaves at one moment in one request.
    Livewire::component('bound-child', new class extends Component
    {
        #[Reactive]
        public int $number;

        public function render(): string
        {
            return '<div></div>';
        }
    });
    FilamentView::registerRenderHook(PanelsRenderHook::PAGE_END, fn (): string => Blade::render('<livewire:bound-child :number="1" />'));

    $page = visitContentForm('getOptionsForJs');

    // As a tap does it: the title is left, and right after it the select opens.
    $page->type('[id="form.title"]', 'Handwerk')
        ->script("document.activeElement.blur(); setTimeout(() => document.getElementById('form.parent_id').click())");
    waitForPanelPage($page, "answers.isLate('getOptionsForJs')");
    $page->type('[id="form.title"]', 'Handwerk seit 1987');
    letAnswerIn($page, 'getOptionsForJs');

    expect($page->value('[id="form.title"]'))->toBe('Handwerk seit 1987');

    $page->assertNoJavaScriptErrors();
});

it('guards once, though wire:navigate runs the scripts of a page anew', function (): void {
    Tenant::factory()->create(['primary_domain' => '127.0.0.1']);

    $page = visit('/panel/login')->assertPathIs('/panel/login');
    $guard = "document.querySelector('script[src*=\"filament-cms-stale-answer-guard\"]')";

    expect($page->script("{$guard} !== null"))->toBeTrue();

    $page->script(<<<JS
        (() => {
            window.guards = 0;
            Livewire.interceptRequest = () => window.guards++;

            document.head.append(Object.assign(document.createElement('script'), {
                src: {$guard}.src,
                onload: () => (window.ranAnew = true),
            }));
        })()
        JS);
    waitForPanelPage($page, 'window.ranAnew');

    expect($page->script('window.guards'))->toBe(0);
});
