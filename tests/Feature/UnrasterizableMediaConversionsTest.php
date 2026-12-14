<?php

use Illuminate\Support\Facades\Storage;
use Mmoollllee\Cms\Cms;
use Mmoollllee\Cms\Support\Media\MediaUrlResolver;
use RalphJSmit\Filament\Explore\ImageGenerators\SvgImageGenerator;
use RalphJSmit\Filament\MediaLibrary\Drivers\MediaLibraryItemDriver;
use Spatie\MediaLibrary\Conversions\Conversion;
use Spatie\MediaLibrary\Conversions\ConversionCollection;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Workbench\App\Models\Tenant;

/*
 * An image the pipeline cannot rasterize — SVG, ICO — gets no conversions.
 * Spatie's SVG generator draws an SVG at its viewBox size for every one of them
 * (a logo of 11223×7203 took 17 s to import), and nothing shows the result: the
 * resolver and the Mediathek's preview use the original. Raster images keep all
 * of theirs; videos and PDFs keep the frontend four, whose stills come from
 * generators of their own.
 */

beforeEach(function () {
    Storage::fake('public');

    $this->svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16"><rect width="16" height="16"/></svg>';
});

/**
 * The names of the conversions the driver registers for a file.
 *
 * @return array<int, string>
 */
function conversionNames(string $mimeType, string $fileName, ?MediaLibraryItemDriver $driver = null): array
{
    $item = new (Cms::mediaItemModel());
    $item->driver($driver ?? app(Cms::mediaDriver()));
    $item->registerMediaConversions((new Media)->forceFill(['mime_type' => $mimeType, 'file_name' => $fileName]));

    return collect($item->mediaConversions)->map(fn (Conversion $conversion) => $conversion->getName())->all();
}

it('registers the conversions a file of each type gets', function (string $mimeType, string $fileName, array $conversions) {
    expect(conversionNames($mimeType, $fileName))->toEqualCanonicalizing($conversions);
})->with([
    'a jpeg' => ['image/jpeg', 'praxis.jpg', ['responsive', '800', '400', 'thumb', 'og']],
    'an svg' => ['image/svg+xml', 'logo.svg', []],
    'an svg stored as text/xml' => ['text/xml', 'logo.svg', []],
    'an svg stored as text/plain' => ['text/plain', 'logo.svg', []],
    'an ico' => ['image/x-icon', 'favicon.ico', []],
    'an ico, as libmagic names it' => ['image/vnd.microsoft.icon', 'favicon.ico', []],
    'a video' => ['video/mp4', 'rundgang.mp4', ['responsive', '800', '400', 'thumb']],
    'a pdf' => ['application/pdf', 'plan.pdf', ['responsive', '800', '400', 'thumb']],
]);

it('keeps a conversion the app switched off off', function () {
    $driver = app(Cms::mediaDriver())->conversionThumb(false);

    expect(conversionNames('image/jpeg', 'praxis.jpg', $driver))->not->toContain('thumb')
        ->toContain('responsive');
});

it('gives an uploaded svg no conversions', function () {
    $item = makeLibraryFile(Tenant::factory()->create(), 'logo.svg', $this->svg);
    $media = itemMedia($item);

    expect($media->mime_type)->toBe('image/svg+xml')
        ->and(ConversionCollection::createForMedia($media))->toBeEmpty()
        ->and($media->getGeneratedConversions()->filter()->all())->toBe([])
        ->and($media->responsive_images)->toBe([])
        ->and(Storage::disk('public')->allFiles(dirname($media->getPathRelativeToRoot())))->toBe([$media->getPathRelativeToRoot()]);
});

it('still gives an uploaded jpeg every conversion', function () {
    $image = imagecreatetruecolor(24, 16);
    ob_start();
    imagejpeg($image);

    $media = itemMedia(makeLibraryFile(Tenant::factory()->create(), 'praxis.jpg', (string) ob_get_clean()));

    expect($media->mime_type)->toBe('image/jpeg')
        ->and($media->getGeneratedConversions()->filter()->keys()->all())
        ->toEqualCanonicalizing(['responsive', '800', '400', 'thumb', 'og']);
});

it('shows an svg from its original, in the Mediathek and on the page', function () {
    $item = makeLibraryFile(Tenant::factory()->create(), 'logo.svg', $this->svg);
    $original = Storage::disk('public')->url(itemMedia($item)->getPathRelativeToRoot());

    $driver = app(Cms::mediaDriver());
    $file = MediaLibraryItemDriver\FileData::fromMediaLibraryItem($item->driver($driver), $driver->getImageGenerators());

    expect($file->getImageGenerator())->toBeInstanceOf(SvgImageGenerator::class)
        ->and($file->getImageGenerator()->getUrl($file, 400))->toBe($original)
        ->and(MediaUrlResolver::url($item->getKey(), '400'))->toBe($original);
});

it('serves an svg that was converted before from its original', function () {
    $item = makeLibraryFile(Tenant::factory()->create(), 'logo.svg', $this->svg);
    $media = itemMedia($item);

    // What an upload left while SVGs still got conversions: flags for
    // conversions the driver no longer registers for the file, whose paths
    // the library refuses to name.
    $media->generated_conversions = ['responsive' => true, '800' => true, '400' => true, 'thumb' => true];
    $media->save();

    expect(MediaUrlResolver::url($item->getKey(), '400'))->toBe(Storage::disk('public')->url($media->getPathRelativeToRoot()))
        ->and(MediaUrlResolver::conversionUrl($item->getKey(), 'thumb'))->toBeNull();
});
