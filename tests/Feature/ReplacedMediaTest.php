<?php

use Illuminate\Support\Facades\Storage;
use Mmoollllee\Cms\Cms;
use Mmoollllee\Cms\Models\Redirect;
use Mmoollllee\Cms\Support\Media\MediaReferences;
use Mmoollllee\Cms\Support\Media\MediaUrlResolver;
use Mmoollllee\Cms\Support\Media\ReplacedMedia;
use RalphJSmit\Filament\Explore\Data\TemporaryFileUploadData;
use RalphJSmit\Filament\MediaLibrary\Drivers\MediaLibraryItemDriver\FileData;
use RalphJSmit\Filament\MediaLibrary\Models\MediaLibraryItem;
use Workbench\App\Models\Content;
use Workbench\App\Models\Tenant;

/*
 * Every address a library item ever had leads to its current file: links
 * stored as text, and those held outside the site, survive a replacement.
 */

beforeEach(function () {
    Storage::fake('public', ['url' => '/storage']);
});

/** Replace the item's file the way the Mediathek does. */
function replaceLibraryFile(MediaLibraryItem $item, string $fileName, string $bytes): void
{
    Storage::disk('public')->put('incoming/'.$fileName, $bytes);

    $driver = app(Cms::mediaDriver());
    $driver->replaceFile(
        FileData::fromMediaLibraryItem($item->refresh()->driver($driver), $driver->getImageGenerators()),
        TemporaryFileUploadData::fromDisk('public', 'incoming/'.$fileName, originalFilename: $fileName),
    );

    MediaUrlResolver::flush();
    MediaReferences::flush();
}

it('leads the address of a replaced file to the current one, however often it is replaced', function () {
    $item = makeLibraryFile(Tenant::factory()->create(), 'preisliste-2026.pdf', '%PDF-1.4 eins');
    $first = MediaUrlResolver::url($item->getKey());

    replaceLibraryFile($item, 'preisliste-2027.pdf', '%PDF-1.4 zwei');
    $second = MediaUrlResolver::url($item->getKey());

    expect($second)->not->toBe($first);
    Storage::disk('public')->assertMissing(str_replace('/storage/', '', $first));
    $this->get($first)->assertStatus(302)->assertRedirect($second);

    replaceLibraryFile($item, 'preisliste-2028.pdf', '%PDF-1.4 drei');
    $third = MediaUrlResolver::url($item->getKey());

    $this->get($first)->assertRedirect($third);
    $this->get($second)->assertRedirect($third);
    expect(ReplacedMedia::currentUrl($third))->toBeNull();
});

it('finds and names a file with umlauts in its name', function () {
    $item = makeLibraryFile(Tenant::factory()->create(), 'broschüre.pdf', '%PDF-1.4 eins');
    $old = MediaUrlResolver::url($item->getKey());

    replaceLibraryFile($item, 'übersicht.pdf', '%PDF-1.4 zwei');

    $location = $this->get(str_replace('ü', '%C3%BC', $old))->assertStatus(302)->headers->get('Location');

    expect($location)->toEndWith('/%C3%BCbersicht.pdf');
});

it('leads a conversion and a srcset candidate to the same conversion of the current image', function () {
    $item = makeLibraryImage(Tenant::factory()->create(), 'fixtures/team.png');
    $old = itemMedia($item);
    $directory = '/storage/'.dirname($old->getPathRelativeToRoot());

    replaceLibraryFile($item, 'team-neu.png', cmsTestPngBytes());

    $this->get("{$directory}/conversions/team-thumb.webp")->assertRedirect(MediaUrlResolver::url($item->getKey(), 'thumb'));
    $this->get("{$directory}/responsive-images/team___responsive_20_20.webp")->assertRedirect(MediaUrlResolver::url($item->getKey(), 'responsive'));
    expect(MediaUrlResolver::url($item->getKey(), 'thumb'))->toContain('/conversions/team-neu-thumb.');
});

it('tells nothing to whoever does not have the exact address', function () {
    config(['cms.media.private' => false]);
    $item = makeLibraryFile($tenant = Tenant::factory()->create(), 'liste.pdf', '%PDF-1.4 eins');
    $legacy = itemMedia($item);
    config(['cms.media.private' => true]);
    replaceLibraryFile($item, 'liste-neu.pdf', '%PDF-1.4 zwei');

    $private = itemMedia($other = makeLibraryFile($tenant, 'plan.pdf', '%PDF-1.4 eins'));
    replaceLibraryFile($other, 'plan-neu.pdf', '%PDF-1.4 zwei');

    // A file stored before the private library was known by id and name.
    expect(ReplacedMedia::currentUrl("/storage/{$legacy->getKey()}/liste.pdf"))->toBe(MediaUrlResolver::url($item->getKey()))
        ->and(ReplacedMedia::currentUrl("/storage/{$legacy->getKey()}/x"))->toBeNull()
        ->and(ReplacedMedia::currentUrl("/storage/{$legacy->getKey()}/conversions/x-thumb.webp"))->toBeNull()
        // One with a directory of its own needs the token, too.
        ->and(ReplacedMedia::currentUrl("/storage/{$private->getKey()}/plan.pdf"))->toBeNull()
        ->and(ReplacedMedia::currentUrl("/storage/{$private->getKey()}-".str_repeat('a', 24).'/plan.pdf'))->toBeNull();
});

it('leaves every other missing file to the app', function () {
    $this->get('/storage/2020/01/alt.pdf')->assertNotFound();
    $this->get('/storage/999-'.str_repeat('a', 24).'/weg.pdf')->assertNotFound();
});

it('forgets the addresses with the item, and never hands them to a copy', function () {
    $tenant = Tenant::factory()->create();
    $item = makeLibraryFile($tenant, 'a.pdf', '%PDF-1.4 eins');
    $old = MediaUrlResolver::url($item->getKey());
    replaceLibraryFile($item, 'b.pdf', '%PDF-1.4 zwei');

    $copyItem = Cms::mediaItemModel()::query()->create(['tenant_type' => $tenant->getMorphClass(), 'tenant_id' => $tenant->getKey()]);
    $copy = itemMedia($item)->copy($copyItem->driver(app(Cms::mediaDriver())), $item->getMediaLibraryCollectionName());

    expect($copy->hasCustomProperty(ReplacedMedia::PROPERTY))->toBeFalse()
        ->and(ReplacedMedia::currentUrl($old))->toBe(MediaUrlResolver::url($item->getKey()));

    $item->delete();

    expect(ReplacedMedia::currentUrl($old))->toBeNull();
});

it('still counts a link to a replaced file as a use of the item', function () {
    $tenant = Tenant::factory()->create();
    $item = makeLibraryFile($tenant, 'preisliste.pdf', '%PDF-1.4 eins');
    $url = MediaUrlResolver::url($item->getKey());

    $page = Content::factory()->for($tenant)->create([
        'title' => 'Preise',
        'blocks' => sectionWith([['type' => 'text', 'data' => ['content' => '<p><a href="'.$url.'">Preisliste</a></p>']]]),
    ]);
    $redirect = Redirect::factory()->create(['tenant_id' => $tenant->getKey(), 'from_path' => '/preisliste', 'to_url' => $url, 'is_active' => true]);

    replaceLibraryFile($item, 'preisliste-neu.pdf', '%PDF-1.4 zwei');

    expect(MediaReferences::of($item->refresh())->map(fn ($usage) => $usage->owner->getKey().$usage->owner::class)->sort()->values()->all())
        ->toBe(collect([$page, $redirect])->map(fn ($owner) => $owner->getKey().$owner::class)->sort()->values()->all());
});
