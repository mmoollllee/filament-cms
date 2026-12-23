<?php

use Filament\Panel;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Workbench\App\Models\Tenant;
use Workbench\App\Models\User;

/**
 * Who may open the panel is asked on every request, not only as a page loads: an account
 * that canAccessPanel() turns away can do nothing more on the pages it still has open.
 */

/** An account its app can lock. */
class LockableUser extends User
{
    public bool $isLocked = false;

    protected $table = 'users';

    public function canAccessPanel(Panel $panel): bool
    {
        return ! $this->isLocked && parent::canAccessPanel($panel);
    }
}

it('refuses an account that was locked while the page was open', function (string $path) {
    actingAsMarketingPanelAdmin();
    $this->actingAs($user = LockableUser::where('email', 'admin@example.test')->firstOrFail());

    $page = $this->get('http://127.0.0.1'.$path)->assertOk()->getContent();
    expect(preg_match('/wire:snapshot="([^"]+)"/', $page, $snapshot))->toBe(1);

    // What the browser sends for a click on the page. Within one process, Livewire asks for
    // a page only once.
    $click = function () use ($snapshot): TestResponse {
        Livewire::flushState();

        return $this->postJson('http://127.0.0.1'.Livewire::getUpdateUri(), ['components' => [[
            'snapshot' => html_entity_decode($snapshot[1], ENT_QUOTES),
            'updates' => [],
            'calls' => [['method' => '$refresh', 'params' => []]],
        ]]], ['X-Livewire' => 'true']);
    };

    $click()->assertOk();

    $user->isLocked = true;

    $click()->assertForbidden();
})->with([
    'a page of the site' => '/panel/contents',
    'the own profile, which belongs to no site' => '/panel/my-profile',
]);

it('takes a person who opens a site they have no access to on to their own', function () {
    $tenant = actingAsMarketingPanelUser('multi@example.test');
    $tenant->users()->detach(auth()->user());

    $this->get('http://127.0.0.1/panel/contents')
        ->assertRedirect('http://'.Tenant::where('site_key', 'acme')->value('primary_domain').'/panel');
});
