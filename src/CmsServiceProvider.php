<?php

namespace Mmoollllee\Cms;

use Datlechin\FilamentMenuBuilder\Models\MenuItem;
use Datlechin\FilamentMenuBuilder\Models\MenuLocation;
use Filament\Facades\Filament;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Mmoollllee\Cms\Console\Commands\ClearTenantCacheCommand;
use Mmoollllee\Cms\Console\Commands\InstallCommand;
use Mmoollllee\Cms\Console\Commands\PruneNotFoundLogsCommand;
use Mmoollllee\Cms\Contracts\AddressReservations;
use Mmoollllee\Cms\Contracts\Tenant;
use Mmoollllee\Cms\Contracts\User;
use Mmoollllee\Cms\Enums\TenantUserRole;
use Mmoollllee\Cms\Enums\TenantVisibility;
use Mmoollllee\Cms\Filament\Providers\BasePanelProvider;
use Mmoollllee\Cms\Mail\TenantInvitationMail;
use Mmoollllee\Cms\Models\Menu;
use Mmoollllee\Cms\Models\Redirect;
use Mmoollllee\Cms\Models\TenantInvitation;
use Mmoollllee\Cms\Observers\ContentCacheObserver;
use Mmoollllee\Cms\Observers\RedirectCacheObserver;
use Mmoollllee\Cms\Policies\ContentPolicy;
use Mmoollllee\Cms\Policies\MediaFolderPolicy;
use Mmoollllee\Cms\Policies\MediaItemPolicy;
use Mmoollllee\Cms\Policies\TenantInvitationPolicy;
use Mmoollllee\Cms\Policies\TenantPolicy;
use Mmoollllee\Cms\Policies\UserPolicy;
use Mmoollllee\Cms\Support\Analytics\Umami;
use Mmoollllee\Cms\Support\ContactLinkShortcodes;
use Mmoollllee\Cms\Support\Media\MediaLibrary;
use Mmoollllee\Cms\Support\Media\MediaReferences;
use Mmoollllee\Cms\Support\Media\References\MenuMediaReferences;
use Mmoollllee\Cms\Support\Media\References\RedirectMediaReferences;
use Mmoollllee\Cms\Support\Media\References\TenantMediaReferences;
use Mmoollllee\Cms\Support\Routing\ContentRenameRedirects;
use Mmoollllee\Cms\Support\Routing\HitRecorder;
use Mmoollllee\Cms\Support\Routing\PathSuggestionResolver;
use Mmoollllee\Cms\Support\Routing\RedirectResolver;
use Mmoollllee\Cms\Support\Shortcodes;
use Mmoollllee\Cms\Support\Tenancy\CurrentTenant;
use Mmoollllee\FilamentTenantAccess\TenantAccess;
use Mmoollllee\Filami\Filami;
use RalphJSmit\Filament\MediaLibrary\Models\MediaLibraryFolder;
use RalphJSmit\Filament\MediaLibrary\Models\MediaLibraryItem;

/**
 * Boots the site layer on top of the content engine ({@see CmsCoreServiceProvider}):
 * tenant-by-host, memberships and invitations (filament-tenant-access), the
 * redirects and 404 handling, menus, the site shell's views, the spam-protected
 * contact shortcodes, Umami provisioning and the cache observers that keep the
 * frontend coherent.
 *
 * Auto-discovered by Laravel (extra.laravel.providers), like the engine's.
 */
class CmsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/cms.php', 'cms');

        $this->app->singleton(HitRecorder::class);
        $this->app->singleton(RedirectResolver::class);
        $this->app->singleton(PathSuggestionResolver::class);
        // The content engine's address seam, answered by the redirects.
        $this->app->bind(AddressReservations::class, ContentRenameRedirects::class);

        // Sites let the engine shape the media library's pipeline (thumbnails,
        // metadata-free derivatives, blurred placeholders, web videos, the delete
        // guard, private paths, upload limits).
        Cms::useMediaPipeline();

        // The engine finds media references in contents and fragments; a site
        // keeps them in its tenants' settings, menus and redirects too. And
        // its tenants decide whether guests may see their pages at all.
        Cms::registerMediaReferenceSources([
            TenantMediaReferences::class,
            MenuMediaReferences::class,
            RedirectMediaReferences::class,
        ]);
        Cms::resolveTenantClosedToGuestsUsing(
            fn (Model $tenant): bool => TenantVisibility::closesToGuests($tenant->getAttribute('visibility')),
        );

        $this->configureTenantAccess();
    }

    /**
     * Membership, invitations and the access list come from
     * filament-tenant-access; this is where the CMS tells it how a CMS install
     * works.
     *
     * In register(), not boot(): the package registers its accept route while
     * booting and reads the path and middleware then. Whole sub-arrays are set,
     * because the package merges its defaults over the top level only — a
     * partial `invitations` array would silently drop the keys it left out.
     *
     * - Models come from the Cms registry, resolved lazily: apps register them
     *   in their own providers, which may run after this one.
     * - Sites have members but no owner.
     * - The accept link keeps its `/_invitation/{token}` path, so links already
     *   sitting in inboxes stay valid, and is signed relative to the host
     *   because every site answers on its own domain.
     */
    protected function configureTenantAccess(): void
    {
        TenantAccess::resolveTenantModelUsing(fn (): string => Cms::tenantModel());
        TenantAccess::resolveUserModelUsing(fn (): string => Cms::userModel());

        config([
            'tenant-access.models' => [
                'tenant' => null,
                'user' => null,
                'invitation' => TenantInvitation::class,
            ],
            'tenant-access.role' => TenantUserRole::class,
            'tenant-access.default_role' => TenantUserRole::Editor->value,
            'tenant-access.owner_column' => null,
            'tenant-access.users' => [
                'search_columns' => ['name', 'email'],
                'order_by' => ['name'],
            ],
            'tenant-access.tables' => [
                'pivot' => 'tenant_user',
                'invitations' => 'tenant_invitations',
            ],
            'tenant-access.invitations' => [
                'expires_after_days' => (int) config('cms.invitations.expires_after_days', 14),
                'from' => ['address' => null, 'name' => null],
                'path' => '_invitation/{token}',
                'middleware' => ['web', 'signed:relative', 'throttle:30,1'],
                'mailable' => TenantInvitationMail::class,
                'queue' => true,
            ],
            'tenant-access.panels' => ['auth' => null],
            'tenant-access.terms' => ['singular' => 'Seite', 'plural' => 'Seiten'],
        ]);
    }

    public function boot(): void
    {
        // Publishable config so apps can scaffold/override config/cms.php with
        // `php artisan vendor:publish --tag=cms-config`. Defaults are also merged at
        // register() time, so publishing is optional.
        $this->publishes([__DIR__.'/../config/cms.php' => config_path('cms.php')], 'cms-config');

        // The site schema (tenants, memberships and invitations, menus, redirects, the
        // 404 log, the users.is_superadmin alter) under the engine's tag, so
        // `vendor:publish --tag=cms-migrations` — and cms:install — copies both sets.
        // Under their own names, as the engine's: the two reference each other both
        // ways (contents → tenants, redirects → contents), and only the original dates
        // interleave them in a working order.
        $this->publishes([__DIR__.'/../database/migrations' => database_path('migrations')], 'cms-migrations');

        // The site layer's views (shells, partials, errors, mail, tenancy) under the
        // `cms` namespace, next to the engine's. Apps override individual views by
        // publishing them to views/vendor/cms.
        $views = __DIR__.'/../resources/views';

        $this->loadViewsFrom($views, 'cms');
        $this->publishes([$views => resource_path('views/vendor/cms')], 'cms-views');

        // The site layer's <x-site.*> components (layout, footer, favicon, …) as a
        // FALLBACK location: the consuming app's own resources/views/components/site/*
        // take precedence (their view path is checked first); these render when none
        // exists (e.g. a standalone install or the testbench).
        $this->app['view']->addLocation($views);
        $this->publishes([
            $views.'/components/site' => resource_path('views/components/site'),
        ], 'cms-site-components');

        // Brand-agnostic frontend view defaults (onepager shell, layout, footer,
        // partials, content/page, errors). Apps override any of these by placing a
        // view at the same path (the app view path wins over this fallback); publish
        // them to customize a copy.
        $this->publishes([
            $views.'/frontend' => resource_path('views/frontend'),
            $views.'/partials' => resource_path('views/partials'),
            $views.'/content' => resource_path('views/content'),
            $views.'/errors' => resource_path('views/errors'),
            $views.'/components/site' => resource_path('views/components/site'),
        ], 'cms-frontend');

        // Both wire the registered Content/Tenant models, which are unset until
        // the app calls Cms::use*Model(). Skip them on an unconfigured install so
        // boot() doesn't fatal before the app is even set up.
        $this->registerMenuTenantScope();

        if (Cms::modelsConfigured()) {
            $this->registerCacheObservers();
            $this->registerPolicies();

            if (MediaLibrary::installed()) {
                $this->registerMediaReferenceFlush();
            }

            // Versions record their author via versionable.user_model — point it
            // at the registered user model (the packaged default assumes
            // \App\Models\User, which the workbench/testbench doesn't have).
            // Retention is env-driven via cms.versions.keep (HasVersions
            // force-deletes pruned rows, so the cap actually frees storage).
            config([
                'versionable.user_model' => Cms::userModel(),
                'versionable.keep_versions' => (int) config('cms.versions.keep', 50),
            ]);
        }

        $this->registerAbilities();

        if (MediaLibrary::installed()) {
            Gate::policy(MediaLibraryItem::class, MediaItemPolicy::class);
            Gate::policy(MediaLibraryFolder::class, MediaFolderPolicy::class);
        }

        // Optional Umami analytics (mmoollllee/filami): every tenant gets its
        // own Umami website, provisioned on creation and kept in sync on
        // rename/domain change. Storage + metadata go through filami's
        // attribute conventions (umami_website_id / name / primary_domain), so
        // app tenant models need no trait. Inert while UMAMI_URL is unset.
        if (Cms::modelsConfigured() && Umami::installed()) {
            Filami::autoProvision(
                Cms::tenantModel(),
                syncOn: ['name', 'primary_domain'],
                // Archived tenants are off the air; giving them a website would
                // only add permanent zero rows to the instance. Apps override
                // this by calling autoProvision() again from their own provider.
                when: fn (Model $tenant): bool => $tenant->getAttribute('visibility') !== TenantVisibility::Archived->value,
            );
        }

        $this->registerShortcodes();

        // Package frontend routes (the async /_resolve404 endpoint). Loaded during boot so it is
        // registered before the app's catch-all `/{path?}` and matched first.
        $this->loadRoutesFrom(__DIR__.'/../routes/frontend.php');

        // Daily pruning of stale, low-traffic 404 logs (runs only where a scheduler is configured).
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('cms:prune-not-found-logs')->daily();
        });

        if ($this->app->runningInConsole()) {
            $this->commands([
                ClearTenantCacheCommand::class,
                InstallCommand::class,
                PruneNotFoundLogsCommand::class,
            ]);
        }
    }

    /**
     * Register the spam-protected contact-link shortcodes ([contact_email_link] /
     * [contact_phone_link]; laravel-spamprotect is a package dependency). Uses the
     * Shortcodes extension hook so registration is deferred to first use (and
     * survives Shortcodes::reset() in tests), and so app-registered shortcodes
     * still compose alongside it.
     */
    protected function registerShortcodes(): void
    {
        Shortcodes::extendDefaultsUsing(fn () => ContactLinkShortcodes::register());
    }

    /**
     * Explicitly map the config-resolved tenant and user models to the site
     * layer's policies (the content policy is the engine's). Required because the
     * policies do not live under the App\Policies convention Laravel's policy
     * guesser relies on.
     */
    protected function registerPolicies(): void
    {
        Gate::policy(Cms::contentModel(), ContentPolicy::class);
        Gate::policy(Cms::tenantModel(), TenantPolicy::class);
        Gate::policy(Cms::userModel(), UserPolicy::class);
        Gate::policy(TenantInvitation::class, TenantInvitationPolicy::class);

        // Accepting an invitation lands in the panel, on the site it was for.
        TenantAccess::redirectAcceptedUsing(
            fn (Model $invitation): string => Filament::getDefaultPanel()->getUrl($invitation->tenant),
        );
    }

    /**
     * The engine's abilities, answered from the site's roles: superadmins
     * administer every site and keep the layout presets; every member may edit
     * rich text as HTML.
     *
     * Plus editorial locking (blendbyte/filament-resource-lock, wired in
     * {@see BasePanelProvider}):
     * - `cms.take-over-lock` decides who may seize a record another editor is
     *   holding ("übernehmen" in the blocking modal): tenant admins, since an
     *   editor stuck behind a colleague's forgotten tab needs someone able to
     *   resolve it before the timeout.
     * - `cms.manage-locks` guards the plugin's lock manager, which lists locks
     *   ACROSS tenants (its model has no tenant scope) — superadmins only.
     */
    protected function registerAbilities(): void
    {
        $isSuperadmin = fn (Authenticatable $user): bool => $user instanceof User && $user->isSuperadmin();

        Gate::define(Cms::ABILITY_ADMINISTER_ALL, $isSuperadmin);
        // Every member of a site may edit rich text as HTML; rendering re-parses it.
        Gate::define(Cms::ABILITY_EDIT_HTML, fn (Authenticatable $user): bool => $user instanceof User);
        Gate::define(Cms::ABILITY_MANAGE_LAYOUT_PRESETS, $isSuperadmin);
        Gate::define('cms.manage-locks', $isSuperadmin);

        Gate::define('cms.take-over-lock', function (Authenticatable $user): bool {
            if (! $user instanceof User) {
                return false;
            }

            if ($user->isSuperadmin()) {
                return true;
            }

            $tenant = app(CurrentTenant::class)->get();

            return $tenant instanceof Tenant
                && $user->tenantRole($tenant) === TenantUserRole::Admin;
        });
    }

    /**
     * Confine the menu-builder's MenuItem to the current tenant.
     *
     * SECURITY. `tenant_id` sits on `menus`, not on `menu_items` — an item's
     * tenant is only implied by its `menu_id`. Filament's tenancy scope reaches
     * Menu (it backs a resource) but never MenuItem, and the plugin has no
     * policy, so its Livewire component passed client-supplied ids straight
     * into unfiltered queries: reorder() mass-updates `whereIn('id', $order)`,
     * and the edit/delete actions resolve by bare id. A tenant editor could
     * therefore read, re-parent, rewrite and delete another tenant's menu items
     * from their own menu page.
     *
     * A whereIn SUBQUERY (not whereHas) is deliberate: it survives the mass
     * update in MenuItemService::updateOrder(), which whereHas would not.
     *
     * Console and queue contexts have no CurrentTenant, so the scope is inert
     * there and seeding/imports keep working unchanged.
     */
    protected function registerMenuTenantScope(): void
    {
        MenuItem::addGlobalScope('cms_tenant', function (EloquentBuilder $query): void {
            $tenant = app(CurrentTenant::class)->get();

            if ($tenant === null) {
                return;
            }

            $query->whereIn(
                'menu_id',
                Menu::query()->where('tenant_id', $tenant->getKey())->select('id'),
            );
        });
    }

    /**
     * Writes of the site layer that can change where library files are used —
     * tenant settings, a menu, a redirect — make the usage list and the delete
     * guard answer from what was just saved, as the engine does for contents
     * and fragments.
     */
    protected function registerMediaReferenceFlush(): void
    {
        foreach ([Cms::tenantModel(), Menu::class, MenuItem::class, Redirect::class] as $model) {
            $model::saved(static function (): void {
                MediaReferences::renew();
            });
            $model::deleted(static function (): void {
                MediaReferences::renew();
            });
        }
    }

    /**
     * Wire the cache-invalidation observer to the config-resolved Content/Tenant
     * models + the package Menu, so frontend caches stay coherent on edits.
     */
    protected function registerCacheObservers(): void
    {
        $observer = new ContentCacheObserver;

        // Content writes move their tenant's cache generation in the engine
        // (CmsCoreServiceProvider); what the site derives from content (404
        // suggestions, the redirect map) lives under the same generation.
        $tenant = Cms::tenantModel();
        $tenant::saved(fn ($record) => $observer->tenantSaved($record));
        $tenant::deleted(fn ($record) => $observer->tenantDeleted($record));

        // Keep the per-tenant active-redirect map coherent + warm when redirects change.
        Redirect::observe(RedirectCacheObserver::class);

        Menu::saved(fn (Menu $menu) => $observer->menuSaved($menu));
        Menu::deleted(fn (Menu $menu) => $observer->menuDeleted($menu));

        // Menu items + locations don't fire Menu events, so structure edits in the
        // panel would leave the per-tenant menu-link cache stale. Observe them too.
        // The package uses datlechin's default item/location models (no override),
        // and the plugin's model accessor needs a booted panel (unavailable here),
        // so reference the concrete classes directly.
        foreach ([MenuItem::class, MenuLocation::class] as $relatedModel) {
            $relatedModel::saved(fn (Model $record) => $observer->menuStructureChanged($record));
            $relatedModel::deleted(fn (Model $record) => $observer->menuStructureChanged($record));
        }
    }
}
