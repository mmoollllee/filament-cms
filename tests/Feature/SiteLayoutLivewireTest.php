<?php

/*
 * One Alpine per page. An app's bundle starts Alpine itself: with Livewire when the page
 * set `window.livewireScriptConfig`, alone when it did not. A page with a Livewire form
 * that does not say so gets two: Livewire injects a script of its own, which brings its
 * Alpine, and the bundle loads another. A form can sit in any block of any page, so the
 * layout says it, not the page.
 */

use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Blade;
use Livewire\Component;
use Livewire\Livewire;
use Mmoollllee\Cms\Support\Tenancy\CurrentTenant;
use Workbench\App\Models\Tenant;

final class SiteLayoutForm extends Component
{
    public function render(): string
    {
        return '<form wire:submit="send"><button>Senden</button></form>';
    }
}

const LIVEWIRE_CONFIG = 'window.livewireScriptConfig = ';

/** An attribute only the script tag carries that Livewire injects. */
const LIVEWIRE_SCRIPT = 'data-update-uri=';

beforeEach(function () {
    // Livewire notes statically that a component has rendered; each test is a new request.
    Livewire::flushState();
    Livewire::component('site-layout-form', SiteLayoutForm::class);

    app(CurrentTenant::class)->set(Tenant::factory()->create(['site_key' => 'default']));
});

/** The page as it leaves the app: Livewire adds its script once the request is handled. */
function deliveredPage(string $blade): string
{
    $response = response(Blade::render($blade));

    event(new RequestHandled(request(), $response));

    return $response->getContent();
}

it('leaves Livewire to the app bundle on a page with a component', function () {
    $html = deliveredPage('<x-site.layout><livewire:site-layout-form /></x-site.layout>');

    expect($html)->toContain('wire:submit="send"')
        ->and(substr_count($html, LIVEWIRE_CONFIG))->toBe(1)
        ->and($html)->not->toContain(LIVEWIRE_SCRIPT);
});

it('leaves a page without a component to the smaller standalone Alpine', function () {
    expect(deliveredPage('<x-site.layout><p>Impressum</p></x-site.layout>'))
        ->not->toContain(LIVEWIRE_CONFIG)
        ->not->toContain(LIVEWIRE_SCRIPT);
});

it('does not repeat what a page has said itself', function () {
    $html = deliveredPage(<<<'BLADE'
        <x-site.layout>
            <livewire:site-layout-form />
            @push('scripts')
                @livewireScriptConfig
            @endpush
        </x-site.layout>
        BLADE);

    expect(substr_count($html, LIVEWIRE_CONFIG))->toBe(1)
        ->and($html)->not->toContain(LIVEWIRE_SCRIPT);
});

it('works in a shell of the app\'s own', function () {
    $html = deliveredPage(<<<'BLADE'
        <!DOCTYPE html>
        <html>
        <head><title>Kontakt</title></head>
        <body>
            <livewire:site-layout-form />
            @include('cms::partials.livewire-script-config')
        </body>
        </html>
        BLADE);

    expect(substr_count($html, LIVEWIRE_CONFIG))->toBe(1)
        ->and($html)->not->toContain(LIVEWIRE_SCRIPT);
});
