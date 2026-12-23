<?php

namespace Mmoollllee\Cms\Filament\Providers;

use Datlechin\FilamentMenuBuilder\FilamentMenuBuilderPlugin;
use Datlechin\FilamentMenuBuilder\MenuPanel\ModelMenuPanel;
use Filament\Actions\Action;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Facades\Filament;
use Filament\Forms\Components\RichEditor;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Filament\PanelProvider as FilamentPanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\HtmlString;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Mmoollllee\Cms\Cms;
use Mmoollllee\Cms\CmsServiceProvider;
use Mmoollllee\Cms\Concerns\Tenant\HasSpamQuestions;
use Mmoollllee\Cms\Contracts\Tenant as TenantContract;
use Mmoollllee\Cms\Filament\Auth\TenantAwareLoginResponse;
use Mmoollllee\Cms\Filament\Concerns\LocksRecords;
use Mmoollllee\Cms\Filament\Locking\ResourceLockPlugin;
use Mmoollllee\Cms\Filament\Pages\Auth\EditProfile;
use Mmoollllee\Cms\Filament\Pages\Auth\Login;
use Mmoollllee\Cms\Filament\Pages\Auth\Register;
use Mmoollllee\Cms\Filament\Pages\Dashboard;
use Mmoollllee\Cms\Filament\Pages\Tenancy\EditTenantProfilePage;
use Mmoollllee\Cms\Filament\Pages\Tenancy\RegisterTenantPage;
use Mmoollllee\Cms\Filament\Resources\Fragments\FragmentResource;
use Mmoollllee\Cms\Filament\Resources\LayoutPresets\LayoutPresetResource;
use Mmoollllee\Cms\Filament\Resources\Locks\LockResource;
use Mmoollllee\Cms\Filament\Resources\Menus\MenuResource;
use Mmoollllee\Cms\Filament\Resources\NotFoundLogs\NotFoundLogResource;
use Mmoollllee\Cms\Filament\Resources\Redirects\RedirectResource;
use Mmoollllee\Cms\Filament\Resources\Users\UserResource;
use Mmoollllee\Cms\Filament\RichEditor\CmsRichEditor;
use Mmoollllee\Cms\Http\Middleware\RedirectUnauthorizedPanelAccess;
use Mmoollllee\Cms\Http\Middleware\ResolveTenantFromHost;
use Mmoollllee\Cms\Models\Menu;
use Mmoollllee\Cms\Sites\SiteExtensionRegistry;
use Mmoollllee\Cms\Support\Analytics\Umami;
use Mmoollllee\Cms\Support\Branding\SiteTokens;
use Mmoollllee\Cms\Support\Media\MediaLibrary;
use Mmoollllee\Filami\Filament\Pages\UmamiStatistics;
use RalphJSmit\Filament\MediaLibrary\Drivers\MediaLibraryItemDriver;
use RalphJSmit\Filament\MediaLibrary\FilamentMediaLibrary;

/**
 * Shared multi-tenant admin panel for the CMS engine.
 *
 * Apps register a thin subclass (in bootstrap/providers.php) that overrides the
 * hook methods below. The base wires login/profile/tenant pages, the core
 * resources (Users, LayoutPresets), the dashboard, middleware, the menu builder
 * plugin and per-tenant branding. Everything app-specific is supplied by the
 * subclass, Filament-style: the tenant-profile page via tenantProfilePage(),
 * and panel options (vite theme, path, page discovery, plugins) fluently on the
 * Panel in configurePanel(). The standard RichEditor configuration (awcodes
 * plugins, custom blocks, toolbar) is provided here and overridable via
 * configureRichEditor().
 */
abstract class BasePanelProvider extends FilamentPanelProvider
{
    public function panel(Panel $panel): Panel
    {
        $panel
            ->default()
            ->id('panel')
            ->path('panel')
            ->login(Login::class)
            // NOT an open sign-up: the page refuses every visit that does not
            // carry a valid, unaccepted invitation token and sends it to the
            // login screen. It exists so an invited person without an account
            // has somewhere to land ({@see Register}).
            ->registration(Register::class)
            ->profile(EditProfile::class)
            ->tenant(Cms::tenantModel(), slugAttribute: 'primary_domain')
            ->tenantDomain('{tenant:primary_domain}')
            ->tenantProfile($this->tenantProfilePage())
            ->tenantRegistration(RegisterTenantPage::class)
            ->brandName(fn (): string => $this->panelBrandName())
            ->brandLogo(fn (): ?string => $this->panelBrandLogoUrl())
            ->brandLogoHeight('2.5rem')
            ->tenantMenuItems([
                'profile' => fn (Action $action): Action => $action
                    ->label('Seiten-Einstellungen')
                    ->icon(Heroicon::OutlinedCog6Tooth)
                    ->sort(-10),
            ])
            ->navigationItems(array_filter([$this->tenantProfileNavigationItem()]))
            ->colors([
                'primary' => Color::Amber,
            ])
            ->renderHook(
                PanelsRenderHook::STYLES_AFTER,
                fn (): HtmlString => new HtmlString($this->panelPrimaryColorStyles()),
            )
            ->sidebarCollapsibleOnDesktop()
            ->maxContentWidth(Width::Full)
            // Filament's pages and actions already call beginDatabaseTransaction(), but it
            // is a no-op until a panel opts in. A content save is atomic on its own — the
            // model wraps itself and the subtree its rename cascades onto in one transaction
            // ({@see \Mmoollllee\Cms\Concerns\Content\GeneratesPathAndSlug::save()}) — but a
            // page save is more than the model: relationship saves, the after-save hooks and
            // the draft clearing belong in the same all-or-nothing.
            ->databaseTransactions()
            ->resources($this->panelResources())
            ->pages($this->panelPages())
            ->widgets([])
            ->middleware([
                ResolveTenantFromHost::class,
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            // Persistent, as Filament's own Authenticate is, which this class extends: Livewire
            // repeats a middleware on its update requests only where that very class is
            // registered for it. Otherwise canAccessPanel() is asked once, as a page loads,
            // and an account locked since keeps working on the pages it has open.
            ->authMiddleware([
                RedirectUnauthorizedPanelAccess::class,
            ], isPersistent: true)
            // ResolveTenantFromHost populates the CurrentTenant singleton that the
            // content policies, resource queries and canAccess() checks all read.
            // It must also run on Livewire's /livewire/update requests — otherwise
            // CurrentTenant is null on every subsequent interaction (opening a
            // record, table actions, pagination) and authorization 403s, even
            // though Filament's own tenant (IdentifyTenant, persistent by default)
            // is still resolved. Registering it as persistent middleware re-runs it
            // on those requests alongside Filament's stack.
            ->persistentMiddleware([
                ResolveTenantFromHost::class,
            ])
            ->plugin($this->resourceLockPlugin())
            ->plugin(
                FilamentMenuBuilderPlugin::make()
                    ->usingResource(MenuResource::class)
                    ->usingMenuModel(Menu::class)
                    ->navigationGroup('Inhalt')
                    ->navigationLabel('Navigation')
                    // Cms::menuLocations() — shared with the cache invalidation
                    // (ContentCacheObserver / cms:clear-tenant-cache).
                    ->addLocations(Cms::menuLocations())
                    ->addMenuPanels([
                        ModelMenuPanel::make('Inhalte')
                            ->model(Cms::contentModel()),
                    ])
            )
            ->renderHook(
                PanelsRenderHook::GLOBAL_SEARCH_START,
                fn (): View => view('cms::filament.header-actions'),
            )
            // Livewire sends the panel's pages with Cache-Control: no-store, so the back
            // button never brings back a page whose state the server has moved past.
            // Safari keeps them in its back/forward cache all the same (to WebKit the
            // header is about the HTTP cache only) and, restoring one, empties every
            // autocomplete="off" input without a default value: the page title, a colour.
            // A panel page Safari restores from that cache loads anew, as Chrome loads it.
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn (): HtmlString => new HtmlString(
                    '<script>window.addEventListener(\'pageshow\', (event) => { if (event.persisted) window.location.reload(); });</script>',
                ),
            );

        // Optional media library — one "Mediathek" per tenant. Only registered
        // when the (commercial) plugin is installed and not opted out; without
        // it the media fields fall back to classic uploads.
        if (MediaLibrary::enabled()) {
            $panel->plugin($this->mediaLibraryPlugin());
        }

        return $this->configurePanel($panel);
    }

    /**
     * Editorial locking: opening a record claims it, everyone else gets the
     * blocking modal ({@see LocksRecords}).
     *
     * Polling is switched ON deliberately — it is the presence heartbeat, and
     * without it a lock is never refreshed after the page load, so a long edit
     * would silently expire mid-session. It runs WITHOUT `pollingVisible()`:
     * that modifier pauses `wire:poll` while the polling element is outside the
     * VIEWPORT, and the plugin renders its observer as a zero-height div at the
     * top of the page — scrolling into the block builder would stop the
     * heartbeat mid-edit. Livewire throttles polling in a backgrounded tab on
     * its own, which is the behaviour actually wanted here.
     *
     * The timeout is deliberately NOT set here: the model trait reads
     * `filament-resource-lock.lock_timeout` and never consults the plugin, so a
     * value set on the plugin alone would be dead configuration. It is bridged
     * into that config key by {@see CmsServiceProvider}, which
     * the plugin's own getter falls back to — one owner, and the manager page
     * and `clear-expired` agree with the model on what expired means.
     *
     * The lock manager lists locks across ALL tenants (it cannot do otherwise —
     * `resource_locks` has no tenant), so it stays out of the navigation and
     * behind the superadmin gate.
     */
    protected function resourceLockPlugin(): ResourceLockPlugin
    {
        return ResourceLockPlugin::make()
            ->userModel(Cms::userModel())
            ->resourceClass(LockResource::class)
            ->usesPollingToDetectPresence()
            ->presencePollingInterval(30)
            ->displayResourceLockOwner()
            ->limitedAccessToResourceLockManager()
            ->gate('cms.manage-locks')
            ->registerNavigation(false)
            ->unlockerLimitedAccess()
            ->unlockerGate('cms.take-over-lock');
    }

    /**
     * The configured media-library plugin (called only when
     * {@see MediaLibrary::enabled()}). Behavior — tenancy, disk, conversions,
     * item model — lives in the driver ({@see Cms::useMediaDriver()});
     * override this method for page-level options (navigation, slug, accepted
     * types, modal width).
     */
    protected function mediaLibraryPlugin(): FilamentMediaLibrary
    {
        $plugin = FilamentMediaLibrary::make()
            ->navigationLabel('Mediathek')
            ->navigationGroup('Inhalt')
            ->slug('mediathek')
            ->acceptVideo()
            ->acceptPdf()
            ->acceptZip()
            ->acceptMicrosoftWord()
            ->acceptMicrosoftExcel()
            ->acceptMicrosoftPowerPoint();

        // Mirror FilamentMediaLibrary::getDefaultDriver(): an EXPLICIT driver
        // skips that method, which is the only place plugin-level
        // ->conversions() / ->spatieTagsIntegration() reach the driver — an
        // app override chaining those would otherwise be silently ignored.
        return $plugin->driver(
            Cms::mediaDriver(),
            modifyDriverUsing: function (MediaLibraryItemDriver $driver) use ($plugin): MediaLibraryItemDriver {
                if (is_bool($conversionsEnabled = $plugin->areConversionsEnabled())) {
                    $driver->conversions($conversionsEnabled);
                }

                if (is_bool($tagsEnabled = $plugin->isSpatieTagsIntegrationEnabled())) {
                    $driver->spatieTagsIntegration($tagsEnabled, $plugin->getSpatieTagsIntegrationModifyQueryCallback());
                }

                return $driver;
            },
        );
    }

    public function register(): void
    {
        parent::register();

        // Host-aware login redirect: send fresh logins to the dashboard of the
        // tenant matching the request host. Apps may rebind to customize.
        $this->app->bind(LoginResponse::class, TenantAwareLoginResponse::class);
    }

    public function boot(): void
    {
        $this->configureRichEditor();
    }

    /**
     * Global RichEditor configuration for the CMS panel: the engine's editor
     * ({@see CmsRichEditor}) — the awcodes/richer-editor plugins, the link picker,
     * custom blocks, HTML preservation and the standard toolbar. Override in a
     * subclass to customize per app.
     */
    protected function configureRichEditor(): void
    {
        RichEditor::configureUsing(fn (RichEditor $component) => CmsRichEditor::configure($component));
    }

    /**
     * The tenant profile page (registered via ->tenantProfile()). Defaults to the
     * package page — branding/contact/SEO plus, when the tenant model uses
     * {@see HasSpamQuestions}, the spam section. Override
     * to point at an app subclass that adds project-specific profile fields.
     *
     * @return class-string
     */
    protected function tenantProfilePage(): string
    {
        return EditTenantProfilePage::class;
    }

    /**
     * The site settings in the sidebar as well as in the tenant menu: a site
     * changes its contact data and notes there more often than anything else the
     * tenant menu offers. Shown to whoever may open the page; null leaves it out.
     *
     * Sort 0 keeps the groups where they are. The panel's own items come before
     * the resources' and those leave their sort open (-1): a lower sort would put
     * "Global" above "Inhalt", a higher one than "SEO"'s (10) would move "Global"
     * below it for an editor who sees no other entry there. Pinning the group
     * order instead would push the groups an app registers itself behind these.
     */
    protected function tenantProfileNavigationItem(): ?NavigationItem
    {
        $page = $this->tenantProfilePage();

        return NavigationItem::make($page::getLabel())
            ->icon(Heroicon::OutlinedCog6Tooth)
            ->group('Global')
            ->sort(0)
            ->url(fn (): ?string => Filament::getTenantProfileUrl())
            ->isActiveWhen(fn (): bool => request()->routeIs($page::getRouteName()))
            ->visible(fn (): bool => ($tenant = Filament::getTenant()) !== null && $page::canView($tenant));
    }

    /**
     * Resources registered in the panel. The default is the full CMS composition:
     * the catch-all content resource (Cms::contentResource()), fragments (when
     * a fragment model is configured), the package core resources, and every
     * site-extension resource. Override only to add app resources or reorder.
     *
     * @return array<int, class-string>
     */
    protected function panelResources(): array
    {
        return [
            Cms::contentResource(),
            ...(Cms::fragmentModel() !== null ? [FragmentResource::class] : []),
            ...$this->coreResources(),
            ...app(SiteExtensionRegistry::class)->allResources(),
        ];
    }

    /**
     * Resources the package itself ships (admin-global, not content).
     *
     * @return array<int, class-string>
     */
    protected function coreResources(): array
    {
        return [
            RedirectResource::class,
            NotFoundLogResource::class,
            LayoutPresetResource::class,
            UserResource::class,
        ];
    }

    /**
     * Panel pages. The shared dashboard, plus the analytics page when
     * mmoollllee/filami is installed — it hides itself from the navigation
     * while Umami is unconfigured, so an app without credentials sees no
     * dead menu entry.
     *
     * @return array<int, class-string>
     */
    protected function panelPages(): array
    {
        return [
            Dashboard::class,
            ...(Umami::installed() ? [UmamiStatistics::class] : []),
        ];
    }

    /**
     * Final hook for app-specific panel tweaks, Filament-style: extra page
     * discovery, plugins, a custom `->path()` or `->viteTheme()`.
     */
    protected function configurePanel(Panel $panel): Panel
    {
        return $panel;
    }

    protected function panelBrandName(): string
    {
        return $this->currentPanelTenant()?->displayName() ?? config('app.name');
    }

    protected function panelBrandLogoUrl(): ?string
    {
        return $this->currentPanelTenant()?->resolvedMainLogoUrl();
    }

    /**
     * Two palettes, one tenant color:
     *
     * - `--primary-*` re-skins Filament's own chrome (buttons, links, focus).
     * - the site design tokens ({@see SiteTokens}) re-skin what the panel shows
     *   OF the website: the RichEditor content and the builder previews, which
     *   are styled by the app's frontend CSS. Without them those areas fall back
     *   to the constant baked into the app's `@theme` block at build time — one
     *   fixed brand for every tenant, and wrong for all but one of them.
     */
    protected function panelPrimaryColorStyles(): string
    {
        $tenant = $this->currentPanelTenant();

        if ($tenant === null) {
            return '';
        }

        $colorVariables = collect(Color::hex($tenant->resolvedPrimaryColor()))
            ->map(fn (string $color, int $shade): string => "--primary-{$shade}: {$color};")
            ->implode(' ');

        // STYLES_AFTER puts this behind the theme stylesheet, so the runtime
        // tokens win over the build-time ones at equal specificity.
        return "<style>:root { {$colorVariables} } ".SiteTokens::cssBlock($tenant).'</style>';
    }

    protected function currentPanelTenant(): ?TenantContract
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof TenantContract ? $tenant : null;
    }
}
