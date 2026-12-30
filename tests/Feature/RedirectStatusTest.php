<?php

use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Mmoollllee\Cms\Enums\RedirectOrigin;
use Mmoollllee\Cms\Filament\Resources\Redirects\Pages\CreateRedirect;
use Mmoollllee\Cms\Filament\Resources\Redirects\Pages\EditRedirect;
use Mmoollllee\Cms\Filament\Resources\Redirects\Pages\ListRedirects;
use Mmoollllee\Cms\Models\Redirect;
use Mmoollllee\Cms\Support\CacheKeys;
use Mmoollllee\Cms\Support\Routing\PathNormalizer;
use Mmoollllee\Cms\Support\Routing\RedirectResolver;
use Mmoollllee\Cms\Support\TenantCache;

/*
 * A redirect saved without a status answers with `cms.redirects.confirmed_status`. The form
 * shows that one as the placeholder, and it is asked for only when somebody is redirected, so
 * a change of the setting reaches the redirects that are there already.
 */

beforeEach(function () {
    $this->tenant = actingAsMarketingPanelAdmin();
});

function statusPlaceholder(Testable $page): ?string
{
    return $page->instance()->form->getFlatFields()['status_code']->getPlaceholder();
}

it('shows the status that applies and saves a redirect without one', function (int $configured, string $placeholder) {
    config(['cms.redirects.confirmed_status' => $configured]);

    $page = Livewire::test(CreateRedirect::class)
        ->assertSchemaStateSet(['status_code' => null])
        ->fillForm(['from_path' => '/alt', 'to_url' => '/neu']);

    expect(statusPlaceholder($page))->toBe($placeholder)
        // The browser's own select shows a placeholder like a chosen option.
        ->and($page->instance()->form->getFlatFields()['status_code']->isNative())->toBeFalse();

    $page->call('create')->assertHasNoFormErrors();
    $redirect = Redirect::query()->where('from_path', '/alt')->sole();

    expect($redirect->status_code)->toBeNull()
        ->and($redirect->resolvedStatusCode())->toBe($configured);
})->with([
    'permanent' => [301, '301 – Dauerhaft'],
    'temporary' => [302, '302 – Temporär'],
    'one the form does not offer' => [308, '308'],
]);

it('redirects with the status that is configured by then', function () {
    Redirect::factory()->for($this->tenant)->create(['from_path' => '/alt', 'status_code' => null]);
    Redirect::factory()->for($this->tenant)->create(['from_path' => '/eigen', 'status_code' => 307]);
    $status = fn (string $path): ?int => app(RedirectResolver::class)->resolve($this->tenant, $path)?->getStatusCode();

    expect($status('/alt'))->toBe(301)->and($status('/eigen'))->toBe(307);

    // No redirect was saved, so the cached map is still the one from above.
    config(['cms.redirects.confirmed_status' => 302]);

    expect($status('/alt'))->toBe(302)->and($status('/eigen'))->toBe(307);
});

it('does not read the map a release before this one cached', function () {
    Redirect::factory()->for($this->tenant)->create(['from_path' => '/alt', 'status_code' => null]);
    // Such a release kept the status as an integer under the engine's key: 0 for a redirect without one.
    app(TenantCache::class)->put($this->tenant->getKey(), CacheKeys::redirects($this->tenant->getKey()), [
        app(PathNormalizer::class)->normalize('/alt') => ['to' => '/veraltet', 'status' => 0],
    ]);

    $response = app(RedirectResolver::class)->resolve($this->tenant, '/alt');

    expect($response?->getStatusCode())->toBe(301)
        ->and($response?->getTargetUrl())->not->toBe('/veraltet');
});

it('shows the default again as soon as the stored status is cleared, and saves the redirect without one', function (RedirectOrigin $origin) {
    $redirect = Redirect::factory()->for($this->tenant)->create(['origin' => $origin, 'status_code' => 302]);

    $page = Livewire::test(EditRedirect::class, ['record' => $redirect->getKey()])
        ->assertSchemaStateSet(['status_code' => 302]);
    expect(statusPlaceholder($page))->toBe('301 – Dauerhaft');

    $page->fillForm(['status_code' => null])->call('save')->assertHasNoFormErrors();

    expect($redirect->refresh()->status_code)->toBeNull()
        ->and($redirect->resolvedStatusCode())->toBe(301);
})->with([RedirectOrigin::Manual, RedirectOrigin::Automatic]);

it('lists the status a redirect answers with', function () {
    $without = Redirect::factory()->for($this->tenant)->create(['status_code' => null]);
    $with = Redirect::factory()->for($this->tenant)->create(['status_code' => 307]);

    Livewire::test(ListRedirects::class)
        ->assertTableColumnStateSet('status_code', 301, $without)
        ->assertTableColumnStateSet('status_code', 307, $with);
});
