<?php

/*
 * The package replaces Filament's builder rendering with vendored Blade
 * equivalents (resources/overrides/filament-forms/…, the view namespace
 * `cms-filament-forms`), re-entered via the explicit ->view() in
 * BlockBuilder::make(). A Filament
 * update that changes the ORIGINAL rendering would be silently swallowed by
 * the override — this guard turns that silence into a failing test.
 *
 * Since Filament 5.7 the builder has no vendor Blade view: it renders via
 * Builder::toEmbeddedHtml() / generateBlockPickerHtml(), wrapped by
 * Field::wrapEmbeddedHtml() (whose wrapper contract the override reproduces
 * as <x-dynamic-component :component="$fieldWrapperView" label-tag="div">).
 * The guard hashes each METHOD SOURCE via reflection — immune to unrelated
 * methods being added or the file being reordered — plus the still-existing
 * block-picker Blade view.
 *
 * When this test fails after a `composer update`:
 *  1. diff the flagged vendor method (or the picker view) against the
 *     previous baseline to see what Filament changed,
 *  2. translate/re-apply the change to the override in
 *     resources/overrides/filament-forms/ (all cms divergences are wrapped in
 *     `cms:start` / `cms:end` markers — everything else must match vendor),
 *  3. update the hash + baseline version below.
 */

use Illuminate\Support\Facades\File;

const FILAMENT_VIEW_BASELINE = 'v5.12.3';

dataset('embedded render methods', [
    // Since v5.12.1 the move and reorder actions carry their reordering attributes
    // themselves (the view no longer adds them), and the screen-reader position texts
    // come from generateReorderingDescriptionHtml(), renamed in v5.12.0.
    'Builder::toEmbeddedHtml' => [
        \Filament\Forms\Components\Builder::class,
        'toEmbeddedHtml',
        'a6b9939d466bc24f6360209f66ba21dd7c4b84b3f8199838d0aef2e04a774b9c',
    ],
    // The INLINE picker HTML; the override renders through the published Blade view
    // below, with the props this method hands it (searchable, searchPrompt, …) and the
    // block groups it heads the blocks with, which the Blade view lacks. Since v5.12 its
    // items show loading through the `fi-disabled`/`fi-loading` classes; the override's
    // items are <x-filament::dropdown.list.item>, which carries the same change.
    'Builder::generateBlockPickerHtml' => [
        \Filament\Forms\Components\Builder::class,
        'generateBlockPickerHtml',
        'd9137f3f7815c15a2635feb0ff5ec3faba62c3ffc57f115be0ae7a0b29c3a89b',
    ],
    // The protected getter the builder override reads each picker block's group with.
    'Builder::getBlockGroup' => [
        \Filament\Forms\Components\Builder::class,
        'getBlockGroup',
        '7b330a4a27ded026a2d8309f6a33d16e7f19856a71f384962940ab1d8a1f3aa8',
    ],
    // Since v5.7 the PHP wrapper finds a field's errors differently, gives the error
    // message an id ({id}-error) and adds a screen-reader text for required fields
    // ({id}-required); since v5.11.1 it wraps the above-, before- and after-content
    // slots in a `fi-fo-field-content-slot` each; since v5.12 the required mark is
    // aria-hidden and followed by a screen-reader label
    // (shouldRenderRequiredMarkDescription()). The override renders the field wrapper
    // view, which carries the same changes.
    'Field::wrapEmbeddedHtml' => [
        \Filament\Forms\Components\Field::class,
        'wrapEmbeddedHtml',
        '809ecb422d18ffb53f1d0fcd52efcce89ab00c5be108930eb2d5b6e9d3578535',
    ],
]);

it('matches the vendor baseline the builder override was translated from', function (string $class, string $method, string $expectedHash) {
    expect(method_exists($class, $method))->toBeTrue(
        "{$class}::{$method}() no longer exists — Filament changed the builder rendering "
            .'architecture again; rebuild filament-cms-core:resources/overrides/filament-forms/components/builder.blade.php '
            .'against the new mechanism and update this guard.',
    );

    $reflection = new ReflectionMethod($class, $method);
    $lines = file($reflection->getFileName());
    $source = implode('', array_slice($lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1));

    expect(hash('sha256', $source))->toBe(
        $expectedHash,
        "Filament changed {$class}::{$method}() since baseline ".FILAMENT_VIEW_BASELINE.'. '
            .'Translate the change into filament-cms-core:resources/overrides/filament-forms/components/builder.blade.php '
            .'(keep the cms:start/cms:end blocks), then update the hash in this test.',
    );
})->with('embedded render methods');

it('matches the vendor baseline the block-picker view override was vendored from', function () {
    $absolute = dirname(__DIR__, 2).'/vendor/filament/forms/resources/views/components/builder/block-picker.blade.php';

    expect(File::exists($absolute))->toBeTrue('Vendor block-picker view is missing — did the Filament view move?');

    expect(hash_file('sha256', $absolute))->toBe(
        'd6a553c0104d51b6663b1e80fb890ed37f04cc0b7d53490eb1026d83e603e4dc',
        'Filament changed the block-picker view since baseline '.FILAMENT_VIEW_BASELINE.'. '
            .'Re-apply the vendor changes to the override in filament-cms-core:resources/overrides/filament-forms/ '
            .'(keep the cms:start/cms:end blocks), then update the hash in this test.',
    );
});

/*
 * Same guard, different vendor: the package's link-suggestions field wrapper
 * (cms::filament.forms.link-suggestions-wrapper) re-implements the markup half
 * of defstudio/filament-searchable-input while reusing its Alpine component.
 * If the vendor changes the Alpine contract (suggestions shape, method names)
 * or its wrapper markup, our wrapper must be reconciled by hand.
 *
 * v5.0.3 guards against a missing suggestions list (`suggestions ?? []`), which
 * our wrapper does as well. Its HTML labels (isHtmlAllowed()) do not apply: a
 * link suggestion renders its title and path as text.
 */
const SEARCHABLE_INPUT_BASELINE = 'v5.0.3';

dataset('searchable-input contract files', [
    'alpine component' => [
        'vendor/defstudio/filament-searchable-input/resources/js/components/searchable-input.js',
        '9e797bdf5cad40319915dc939bb23171dca35fc75a226da14c1da806a0905965',
    ],
    'wrapper view' => [
        'vendor/defstudio/filament-searchable-input/resources/views/components/wrapper.blade.php',
        'dbdd81c7e48f8daa595fcebced65f5991a94e19a553b5a7573ea4e25867ddda7',
    ],
]);

it('matches the searchable-input baseline the link-suggestions wrapper was built against', function (string $vendorPath, string $expectedHash) {
    $absolute = dirname(__DIR__, 2).'/'.$vendorPath;

    expect(File::exists($absolute))->toBeTrue("Vendor file {$vendorPath} is missing — did the searchable-input package restructure?");

    expect(hash_file('sha256', $absolute))->toBe(
        $expectedHash,
        "defstudio/filament-searchable-input changed {$vendorPath} since baseline ".SEARCHABLE_INPUT_BASELINE.'. '
            .'Reconcile resources/views/filament/forms/link-suggestions-wrapper.blade.php with the new '
            .'Alpine contract/markup, then update the hash in this test.',
    );
})->with('searchable-input contract files');
