<?php

use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Mmoollllee\Cms\Enums\TenantUserRole;
use Mmoollllee\Cms\Filament\Resources\Users\Pages\CreateUser;
use Mmoollllee\Cms\Filament\Resources\Users\Pages\EditUser;
use Mmoollllee\Cms\Filament\Resources\Users\Pages\ListUsers;
use Mmoollllee\Cms\Filament\Resources\Users\UserResource;
use Workbench\App\Models\Tenant;
use Workbench\App\Models\User;

/**
 * Two different things a panel calls "removing a user", kept apart on purpose:
 * ending a MEMBERSHIP (tenant-scoped, what a site admin means) and deleting the
 * ACCOUNT (global, and therefore superadmin-only) — see UserPolicy.
 */
it('lets a tenant admin end a membership without touching the account', function () {
    $tenant = actingAsMarketingPanelUser('admin-a@example.test');

    $member = User::factory()->create();
    $other = Tenant::factory()->create();
    $tenant->addUser($member, TenantUserRole::Editor);
    $other->addUser($member, TenantUserRole::Editor);

    Livewire::test(ListUsers::class)
        // Rows are arrays keyed by type, not Eloquent records — members and
        // pending invitations share one table.
        ->callAction(TestAction::make('remove')->table('member-'.$member->getKey()));

    expect($tenant->fresh()->hasUser($member))->toBeFalse()
        ->and(User::query()->whereKey($member->getKey())->exists())->toBeTrue()
        ->and($other->fresh()->hasUser($member))->toBeTrue();
});

it('keeps account deletion away from tenant admins', function () {
    actingAsMarketingPanelUser('admin-a@example.test');

    $member = User::factory()->create();
    Filament::getTenant()->addUser($member, TenantUserRole::Editor);

    expect(auth()->user()->can('delete', $member))->toBeFalse()
        ->and(auth()->user()->can('detach', $member))->toBeTrue();
});

it('lets a superadmin delete the account itself', function () {
    actingAsMarketingPanelUser('admin-a@example.test');

    $superadmin = User::factory()->create(['is_superadmin' => true]);
    $this->actingAs($superadmin);

    $member = User::factory()->create();
    Filament::getTenant()->addUser($member, TenantUserRole::Editor);

    Livewire::test(ListUsers::class)
        ->callAction(TestAction::make('delete')->table('member-'.$member->getKey()));

    expect(User::query()->whereKey($member->getKey())->exists())->toBeFalse();
});

it('never offers either removal for the acting user', function () {
    actingAsMarketingPanelUser('admin-a@example.test');

    $self = auth()->user();

    expect($self->can('detach', $self))->toBeFalse()
        ->and($self->can('delete', $self))->toBeFalse();
});

it('offers direct assignment to superadmins only', function () {
    actingAsMarketingPanelUser('admin-a@example.test');

    Livewire::test(ListUsers::class)->assertActionHidden('assignDirectly');

    $this->actingAs(User::factory()->create(['is_superadmin' => true]));

    Livewire::test(ListUsers::class)->assertActionVisible('assignDirectly');
});

it('assigns an existing account to the tenant without a mail', function () {
    $tenant = actingAsMarketingPanelUser('admin-a@example.test');

    $this->actingAs(User::factory()->create(['is_superadmin' => true]));
    $newcomer = User::factory()->create();

    Livewire::test(ListUsers::class)
        ->callAction('assignDirectly', [
            'user_ids' => [$newcomer->getKey()],
            'role' => TenantUserRole::Admin->value,
        ]);

    expect($newcomer->fresh()->tenantRole($tenant))->toBe(TenantUserRole::Admin);
});

it('leaves current members out of the assignment picker', function () {
    $tenant = actingAsMarketingPanelUser('admin-a@example.test');

    $this->actingAs(User::factory()->create(['is_superadmin' => true]));
    $member = User::factory()->create();
    $tenant->addUser($member, TenantUserRole::Editor);
    $outsider = User::factory()->create();

    $options = (new ReflectionMethod(ListUsers::class, 'assignableUserOptions'))
        ->invoke(app(ListUsers::class));

    expect($options)->not->toHaveKey($member->getKey())
        ->and($options)->toHaveKey($outsider->getKey());
});

it('gives a new account the default role where nobody chooses one', function (array $chosen, TenantUserRole $stored) {
    $tenant = actingAsMarketingPanelUser('admin-a@example.test');

    Livewire::test(CreateUser::class)
        ->fillForm([
            'name' => 'Neue Person',
            'email' => 'neu@example.test',
            'password' => 'ein-langes-passwort',
            'password_confirmation' => 'ein-langes-passwort',
            ...$chosen,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(User::query()->where('email', 'neu@example.test')->sole()->tenantRole($tenant))->toBe($stored);
})->with([
    'nothing chosen' => [[], TenantUserRole::Editor],
    'a role chosen' => [['role' => TenantUserRole::Admin->value], TenantUserRole::Admin],
]);

it('asks for the role of an existing member instead of falling back to the default', function () {
    $tenant = actingAsMarketingPanelUser('admin-a@example.test');
    $member = User::factory()->create(['name' => 'Alter Name']);
    $tenant->addUser($member, TenantUserRole::Admin);

    Livewire::test(EditUser::class, ['record' => $member->getKey()])
        ->assertSchemaStateSet(['role' => TenantUserRole::Admin->value])
        ->fillForm(['name' => 'Neuer Name', 'role' => null])
        ->call('save')
        ->assertHasFormErrors(['role' => 'required']);

    expect($member->refresh()->name)->toBe('Alter Name')
        ->and($member->tenantRole($tenant))->toBe(TenantUserRole::Admin);
});

/**
 * A role that is taken out of the enum leaves its value behind in the memberships that had it.
 */
it('lets an administrator give a new role to a member whose stored role no longer exists', function () {
    $tenant = actingAsMarketingPanelUser('admin-a@example.test');
    $member = User::factory()->create(['name' => 'Alter Name']);
    $tenant->users()->attach($member, ['role' => 'gone']);

    Livewire::test(ListUsers::class)->assertSee('Alter Name');

    $page = Livewire::test(EditUser::class, ['record' => $member->getKey()])
        ->assertSchemaStateSet(['role' => null])
        ->fillForm(['name' => 'Neuer Name'])
        ->call('save')
        ->assertHasFormErrors(['role' => 'required']);

    // Neither the new name nor a role nobody chose.
    expect($member->refresh()->name)->toBe('Alter Name')
        ->and($tenant->users()->whereKey($member)->sole()->membership->role)->toBe('gone');

    $page->fillForm(['role' => TenantUserRole::Editor->value])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($member->refresh()->name)->toBe('Neuer Name')
        ->and($member->tenantRole($tenant))->toBe(TenantUserRole::Editor);
});

it('gives a member whose stored role no longer exists no rights over the access of others', function () {
    $tenant = actingAsMarketingPanelUser('admin-a@example.test');
    $member = User::factory()->create();
    $tenant->users()->attach($member, ['role' => 'gone']);
    $this->actingAs($member);

    expect($member->tenantRole($tenant))->toBeNull()
        ->and(UserResource::canAccess())->toBeFalse()
        ->and(UserResource::canCreate())->toBeFalse()
        ->and($member->can('manageMembers', $tenant))->toBeFalse()
        ->and($member->can('inviteMembers', $tenant))->toBeFalse();
});
