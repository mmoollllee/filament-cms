<?php

/**
 * A panel page left open through a deploy, or past its session: the server refuses its calls
 * with 419, and the page asks in German whether to load it anew. That is expired-page.js of
 * filament-cms-core; Livewire itself asks in English.
 */

use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Livewire\Component;
use Livewire\Livewire;
use Pest\Browser\Api\AwaitableWebpage;
use Workbench\App\Models\Tenant;

uses(RefreshDatabase::class);

/**
 * A panel page that polls. From now on the server refuses its calls with `$status`; the page
 * counts them, notes what it asks and gets `$answer`.
 */
function refusedPanelPage(int $status, bool $answer = false): AwaitableWebpage
{
    Tenant::factory()->create(['primary_domain' => '127.0.0.1']);
    Livewire::component('polling', new class extends Component
    {
        public function render(): string
        {
            return '<div wire:poll.50ms></div>';
        }
    });
    FilamentView::registerRenderHook(PanelsRenderHook::BODY_END, fn (): string => Blade::render('<livewire:polling />'));

    // Typed before Livewire has started, the address would be gone again.
    $page = visit('/panel/login')
        ->assertScript('window.Livewire?.all().length > 0')
        ->type('[id="form.email"]', 'anna@example.test');
    $answer = json_encode($answer);
    $page->script(<<<JS
        (() => {
            window.calls = 0;
            window.questions = [];
            window.confirm = (question) => window.questions.push(question) && {$answer};
            Livewire.interceptRequest(() => { window.calls++; });
        })()
        JS);

    Event::listen(RouteMatched::class, function (RouteMatched $event) use ($status): void {
        abort_if($event->route->named('*livewire.update'), $status);
    });

    return $page;
}

it('asks once in German whether to load an expired page anew, and stops polling', function (): void {
    $page = refusedPanelPage(419)->assertScript('window.questions.length > 0');

    // What somebody does on the page still reaches the server, without another question.
    $page->script('(async () => { window.calls = 0; await Livewire.first().$refresh().catch(() => {}); })()');
    $page->wait(0.5);

    expect($page->script('window.calls'))->toBe(1)
        ->and($page->script('window.questions'))->toBe(["Ihre Sitzung ist abgelaufen.\nMöchten Sie die Seite neu laden?"])
        ->and($page->value('[id="form.email"]'))->toBe('anna@example.test');

    $page->assertNoJavaScriptErrors();
});

it('loads an expired page anew after a yes', function (): void {
    refusedPanelPage(419, answer: true)
        ->assertScript('window.questions === undefined && window.Livewire?.all().length > 0');
});

it('leaves every other error to Livewire', function (): void {
    $page = refusedPanelPage(500)->assertScript("document.getElementById('livewire-error') !== null");

    expect($page->script('window.questions'))->toBe([]);
});
