# filament-cms — Customization Guide

`mmoollllee/filament-cms` is the shared engine for multi-tenant marketing sites. It ships
the routing/templating engine, the content-type (blueprint) + site-extension system, the
block builder, the RichEditor stack, field kits, shortcodes, redirects/404 handling and
the Filament admin panel. The full feature list with examples: [FEATURES.md](FEATURES.md).

**Design principle:** the package is the *updatable baseline*. Everything project-specific —
content types, models, layouts, templates, extra fields/blocks/shortcodes — stays in the
consuming app and is layered on top via config, contracts, traits and extension hooks.
Improvements made while building site N reach sites 1…N-1 with `composer update`.

The provider `Mmoollllee\Cms\CmsServiceProvider` is **auto-discovered**, so requiring the
package wires the engine singletons (incl. the block registry), views, policies, cache
observers, the `/_resolve404` route and the scheduled 404-pruning.

---

## 1. Engine wiring — the `Cms::` registry + `config/cms.php`

Everything structural is registered **in code** from a service provider
(`cms:install` scaffolds `App\Providers\CmsServiceProvider` for exactly this),
following the Cashier/Sanctum `use*Model()` convention. Panel options (path,
vite theme, page discovery) are NOT registered here — set them fluently on the
Panel in your `PanelProvider`, Filament-style (see §9).

```php
use Mmoollllee\Cms\Cms;

public function register(): void
{
    // REQUIRED: the app models the engine resolves at runtime (see §2).
    Cms::useContentModel(\App\Models\Content::class);
    Cms::useTenantModel(\App\Models\Tenant::class);
    Cms::useFragmentModel(\App\Models\Fragment::class); // optional — enables the FragmentResource
    // Cms::useUserModel(…);                            // optional — default: auth.providers.users.model

    // Base resource per-type content resources extend (see §3).
    // Cms::useResourceBase(TenantScopedContentResource::class);

    // Site-extension discovery (see §3). Default: app_path('Sites') → App\Sites.
    // Cms::discoverSitesIn(app_path('Sites'), 'App\\Sites');

    // Builder blocks + allowlists (see §8). Default: the core blocks.
    // Cms::registerBlocks([...Cms::defaultBlocks(), FragmentBlock::class, MyBlock::class]);
    // Cms::allowSectionChildren('my-site-key', ['text', 'media', 'listing']);
    // Cms::allowRootBlocks('my-site-key', ['section', 'hero']);

    // Content templates render besides the page blocks — linked from the content
    // form's "Außerdem auf dieser Seite" box (see §8).
    // Cms::templateEmbeds('content.product', fragments: ['contact-box'], contentTypes: ['shop.offer']);

    // Catch-all resource + opt-in "Titelbereich" on its form (see §9).
    // Cms::useContentResource(CatchAllContentResource::class);
    // Cms::enableContentPageHeader();

    // Menu-builder locations — panel plugin + cache invalidation share this list.
    // Cms::useMenuLocations(['header' => 'Hauptmenü', 'footer' => 'Sekundär-Navigation']);
    // Opt-in: child menu items as `children` in Menu::linksForLocation() + the flyout.
    // Cms::enableNestedMenus();

    // RichEditor button group: icons of the app's `icon` set besides the arrows (see §7).
    // Cms::registerButtonIcons(['phone' => 'Telefon', 'mail' => 'E-Mail']);

    // Frontend fallback views: footer claim (see §5 for merge-tag labels).
    // Cms::useFooterTagline('…');
}
```

`config/cms.php` keeps only environment-driven settings — publishing it is
optional (`php artisan vendor:publish --tag=cms-config`), every value is
env-backed:

```php
return [
    // Tenant whose branding satellites inherit (null = lowest-id tenant).
    'default_branding_tenant_id' => env('CMS_BRANDING_TENANT_ID'),

    // Local-env login prefill (null = never prefill).
    'dev_login' => [
        'email' => env('CMS_DEV_LOGIN_EMAIL'),
        'password' => env('CMS_DEV_LOGIN_PASSWORD'),
    ],

    // Redirect + 404 subsystem — see config/cms.php for the full annotated set.
    'redirects' => [ /* enabled, auto_redirect, thresholds, statuses, pruning, … */ ],
];
```

(The Seiten-Typ choice is a BLUEPRINT flag, not wiring — see §3.)

---

## 2. Models & contracts

The engine never references your concrete models — it types against
`Mmoollllee\Cms\Contracts\{Content, Tenant, User, Fragment}` and resolves classes via
the `Cms::use*Model()` registrations (getters: `Cms::contentModel()` etc.). Your app
owns its models, columns and relations.

> **Shortcut:** `php artisan cms:install` scaffolds all of this (models on the traits
> below, `CmsServiceProvider` with the models registered, panel provider, frontend
> routes) — see the README quick start. The rest of this section explains what the
> scaffolding gives you.

**Everything the engine expects beyond the interface methods ships as package traits** —
use them instead of copying code; improvements reach every site via `composer update`:

```php
use Blendbyte\FilamentResourceLock\Models\Concerns\HasLocks;
use Mmoollllee\Cms\Concerns\Content\{AssignsCurrentTenant, ConvertsUploadedVideos,
    GeneratesPathAndSlug, HasPublishingStatus, ProvidesMenuPanel, ResolvesLayoutPresets};
use Mmoollllee\Cms\Concerns\{HasDraft, HasVersions};

class Content extends Model implements \Mmoollllee\Cms\Contracts\Content, MenuPanelable
{
    use AssignsCurrentTenant;     // fills tenant_id from the resolved host tenant
    use ConvertsUploadedVideos;   // dispatches the video re-encode job on save
    use GeneratesPathAndSlug;     // path/slug generation incl. non-routable types
    use HasDraft;                 // "Entwurf speichern" stash + Vorschau overlay
    use HasLocks;                 // editorial locking — one editor per record at a time
    use HasPublishingStatus;      // status(), resolved_status, scopePublished/VisibleTo/OfType
    use HasVersions;              // snapshot per applied change + Revisionen/restore
    use ProvidesMenuPanel;        // MenuPanelable: "Inhalte" source of the menu builder
                                  // (pages + sections; add project types via
                                  // menuPanelContentTypes())
    use ResolvesLayoutPresets;    // resolvedLayoutPreset() for the frontend

    // yours: casts, relations (tenant/parent/children), payload accessors, …
}

use Mmoollllee\Cms\Concerns\Tenant\{HasContents, HasSpamQuestions, HasTenantUsers,
    InheritsBranding};

class Tenant extends Model implements \Mmoollllee\Cms\Contracts\SiteTenant
{
    use HasContents;              // contents() + visibleContents()
    use HasSpamQuestions;         // tenant-configured spam-protection questions
    use HasTenantUsers;           // users()/creator(), hasUser(), isVisibleTo()
    use InheritsBranding;         // resolved*() branding cascade + SEO defaults

    // yours: $fillable, casts (visibility, social_links, imprint/privacy_data), …
}

use Mmoollllee\Cms\Concerns\User\BelongsToTenants;

class User extends Authenticatable implements FilamentUser, HasDefaultTenant, HasTenants,
    \Mmoollllee\Cms\Contracts\User
{
    use BelongsToTenants;         // tenants()/roles + host-aware Filament tenancy methods
}

// The Fragment model takes the same opt-in workflow traits:
class Fragment extends Model implements \Mmoollllee\Cms\Contracts\Fragment
{
    use HasDraft;
    use HasLocks;
    use HasVersions;
    use ResolvesFragmentWithCascade;   // resolveFragment() + branding cascade
}
```

`HasDraft`, `HasLocks` and `HasVersions` are **opt-in and independent**: they need the
`draft` column / the `resource_locks` + `versions` tables (all in the published
migrations), and every UI element they drive hides on models that don't use them — so a
package upgrade never breaks an install that has not adopted them yet. Details:
[FEATURES.md → Drafts & preview](FEATURES.md#drafts--preview),
[Editorial locking](FEATURES.md#editorial-locking) and
[Versioning & restore](FEATURES.md#versioning--restore).

`ConvertsUploadedVideos` hooks `saved()` and walks the model's media blocks, so **saving
a content reads the `public` disk** — `VideoConversionHelper` calls `exists()`/`size()` on
every media path. Two consequences for consuming apps:

- In tests, fake the disk (`Storage::fake('public')`). Without it the fixtures land in
  the app's real `storage/app/public`, beside production media, and stay there.
- Non-MP4 containers (`.mov`, `.avi`, `.wmv`) always convert; an MP4 only gets
  re-encoded above `cms.video.recompress_threshold` (default 10 MB). Lower that key in
  a test to exercise the size branch with a few bytes instead of a real oversized file:

  ```php
  config(['cms.video.recompress_threshold' => 100]);
  ```

What the tenant/user traits cover in detail:

- **`InheritsBranding`** — the full branding cascade: every `resolved*()` method
  (brand name/claim, logos, favicon, primary color, SEO title/description, OG image,
  social links) falls back from the tenant's own value to the branding tenant
  (`cms.default_branding_tenant_id`, default: lowest-id tenant), then to a default.
  Also `frontendTitleFor()`, `displayName()`, `isBrandingSource()` and the
  `DEFAULT_PRIMARY_COLOR` constant.
- **`HasTenantUsers`** — `users()`/`creator()` relations (resolved via
  `Cms::userModel()`), `hasUser()` and the `isVisibleTo()` visibility rules.
- **`HasContents`** — `contents()` + `visibleContents()`. Override
  `visibleContents()` in the model for project-specific filtering (the class
  method wins over the trait).
- **`BelongsToTenants`** (User) — `tenants()` relation, `isSuperadmin()`,
  `tenantRole()`, and the host-aware Filament tenancy methods (`canAccessPanel()`,
  `getTenants()`, `getDefaultTenant()`). Keep `is_superadmin` OUT of `$fillable` —
  it is a global authorization kill-switch; set it explicitly (factory state /
  seeder), never from request data. The panel asks `canAccessPanel()` on every
  request, Livewire's included: an override that turns an account away locks it at
  once, on the pages it has open as well.
- **Fragment** (optional): `ResolvesFragmentWithCascade` trait + `Contracts\Fragment`.

Column expectations stay app-side (see the workbench models / the `cms:install`
stubs for the reference `$fillable` + casts): Content casts `blocks`/`payload`/
`meta`/`layout_preset_ids` (array), `publish_from`/`publish_until` (datetime),
`visibility` (`ContentVisibility`); Tenant casts `visibility` (`TenantVisibility`)
and `social_links`/`imprint_data`/`privacy_data` (array).

> Blade icons: `IconOptions` and the `[logo]` shortcode render app-registered icon sets
> with prefixes `icon` and `image` (config/blade-icons.php). Register those sets (or
> avoid the features) — an unregistered set throws `SvgNotFound` at render time.

---

## 3. Site extensions, blueprints & content resources

A **site extension** (`<sites.path>/<Name>/SiteExtension.php` implementing
`Contracts\SiteExtension`) is auto-discovered and groups content types for a tenant
`site_key`. The `default` extension (shipped by the package) always loads; the tenant's
`site_key` extension loads on top. An app's own `App\Sites\Default\SiteExtension` replaces
the package's — while notices are enabled it has to extend
`Mmoollllee\Cms\Sites\Default\SiteExtension`, which brings them.

```php
namespace App\Sites\MySite;

class SiteExtension implements \Mmoollllee\Cms\Contracts\SiteExtension
{
    use DiscoversSiteBlueprints;   // finds <dir>/<Type>/Blueprint.php
    use DiscoversSiteResources;    // finds <dir>/<Type>/Resource.php

    public function siteKey(): string { return 'my-site'; }
}
```

A **content type** is a `Blueprint` (extend `ConfiguredContentBlueprint`, set
`$key`, `$label`, `$defaultTemplate`, `$urlPathPrefix`, `$hasBuilder`, `$isRoutable`,
`$allowedParentTypes`, …) plus an optional Filament `Resource` extending
`Cms::resourceBase()`. Discovery only registers resources extending that base.

**Pages are 3-liners** — extend the package base pages and inherit the
payload-preserving saves, child-management actions, parent-scoped listings and the wide
layout (the builders' copy & paste and drag & drop need no page wiring):

```php
class ListPage extends \Mmoollllee\Cms\Filament\Resources\Contents\Pages\ContentListPage
{
    protected static string $resource = Resource::class;
}
// same for CreatePage extends ContentCreatePage, EditPage extends ContentEditPage
```

**Non-routable types (`$isRoutable = false`)**: no URL — the form swaps "Pfad" for a
tenant-unique slug, `path` stays null. For embedded-but-referenceable content
(FAQ items, team members, services listed by a listing block).

**Hierarchy (`$allowedParentTypes`)**: declares which types a record may nest under —
it drives the parent select, breadcrumbs, the "… verwalten" child actions and
parent-scoped listings, and it is enforced on save for every writer (`ValidParent`),
together with two rules that hold for every type: the parent belongs to the record's own
tenant, and it is not the record or one of its descendants. `default.page` allows
`default.page` out of the box. For routable types WITHOUT a `urlPathPrefix` the path
follows the parent (parent path + own segment, subtree moves on rename); a
`urlPathPrefix` keeps type-based paths instead. Such a type declares no parent types,
and an empty list means "not constrained" — a resource of its own may still file its
records under a page of the tenant for structure (a hidden `parent_id` defaulting to
the listing section), which the URL never reads.

**Top-level types (`$allowsParent = false`)**: a record of the type never sits below
another one. The form offers no parent, and the saving hook refuses one from every
writer, so its path stays at the root. Such a type lists no parent types; the blueprint
registry refuses the two together.

**Seiten-Typ select (`$offeredInTypeSelect`)**: the catch-all form shows its type
select only when the site has more than one offered routable type. `default.section`
ships with the flag OFF — an onepager site enables it by **overriding the blueprint
per site** (same key, subclass; the site extension's blueprint replaces the default
one for that site):

```php
// app/Sites/Jobs/Section/Blueprint.php — discovered like any site blueprint
class Blueprint extends \Mmoollllee\Cms\Sites\Default\Section\Blueprint
{
    protected bool $offeredInTypeSelect = true;
}
```

**Expected expiry (`$expiresByDesign`)**: the dashboard's "Zu erledigen" list flags
expired records, because a page whose `publish_until` passed usually fell offline by
accident. Types whose records are meant to run out — site notices, time-boxed offers —
set the flag, and their expired records stay off that list (scheduled records and
draft stashes of the type are still listed):

```php
class Blueprint extends ConfiguredContentBlueprint
{
    protected string $key = 'shop.offer';

    protected bool $expiresByDesign = true;
}
```

**Embedding non-routable records**: a record without a page of its own previews on the
page that embeds it, and its "Vorschau" names it (`?preview_focus=ID`). Query such
records with the viewing user — `visibleTo($tenant, request()->user())`, as the listing
block does — and a member's preview shows every entry, unpublished ones included. A slot
that shows ONE entry of several orders the focused one first, so the "Vorschau" of an
older or a scheduled entry shows that entry:

```php
Content::query()->visibleTo($tenant, request()->user())->ofType('shop.offer')
    ->previewFocusFirst()->orderByDesc('publish_from')->first();
```

**Notices (opt-in)**: `Cms::enableNotices()` in a service provider's `register()` adds the
`default.notice` type ("Hinweise": title, rich text, publishing window) and its resource.
The package's fallback page template (`content.page`) renders them above the homepage's
blocks — a standalone homepage or an onepager's start section alike; the shells stay
banner-free, since every onepager section renders that template. An app with its own templates
places `<x-cms::notices class="…" />` itself and names those templates, so their pages point
editors to the notices:

```php
Cms::enableNotices(on: ['acme.content.home', 'acme.content.kontakt']);
```

The component renders markup only — style `.notices` (the stack), `.notice` and
`.notice-title` in the site CSS (`richtext` carries the text). For other markup, override
`resources/views/vendor/cms/components/notices.blade.php` and keep
`Notices::shown($tenant, request()->user())` as the query.

---

## 4. Field kits

Fluent field-set builders (`Mmoollllee\Cms\Fields\FieldKit`):

```php
SeoFields::make()->toArray();                       // all fields
SeoFields::make()->without('og_image')->toArray();  // drop some
SeoFields::make()->only('title', 'description');    // keep some
PublishingFields::make()->extend([$extra])->prepend([$first])->toArray();
```

Shipped kits: **`SeoFields`**, **`PublishingFields`**
(`->defaultVisibilityUsing(fn (Get $get) => …)`), **`PageHeaderFields`**
(`->uploadDirectory($dir)`). Wiring is per-resource: compose, reorder, extend or replace.

---

## 5. Shortcodes

`Support\Shortcodes` provides the `[token]` mechanism + generic tenant shortcodes
(`[logo]`, `[company_name]`, `[contact_email]`, …). Render with `Shortcodes::render($html)`
— `RichText::render()` does it for you.

```php
// Replace the RichEditor merge-tag picker labels (e.g. CmsServiceProvider)
Shortcodes::useMergeTags(['company_name' => 'Firmenname', /* … */]);

// project shortcodes, reset-safe (e.g. CmsServiceProvider::boot())
Shortcodes::extendDefaultsUsing(function (): void {
    Shortcodes::register('my_tag', fn (array $attrs): string => '<span>…</span>');
    Shortcodes::registerMergeTagValue('my_tag', fn () => '…');

    // A PACKAGE adds its tag to whatever list the app uses (label + value in one
    // call) — merged on top of useMergeTags(), so it survives an app's own list.
    Shortcodes::registerMergeTag('my_package_tag', 'Paket-Tag', fn () => new HtmlString('…'));
});
```

The spam-protected `[contact_email_link]`/`[contact_phone_link]` ship in the package
(`ContactLinkShortcodes`, registered automatically — laravel-spamprotect is a
package dependency).

---

## 6. Page header (opt-in)

The base content resource's `pageHeaderSection()` hook returns `null` — a resource has
**no** page header unless it opts in:

```php
class Resource extends TenantScopedContentResource
{
    use \Mmoollllee\Cms\Filament\Resources\Concerns\RendersPageHeader;
}
```

(Or override `pageHeaderSection()` directly. The catch-all resource opts in via
`Cms::enableContentPageHeader()`.)

---

## 7. RichEditor stack

The panel applies the standard editor config globally
(`BasePanelProvider::configureRichEditor()`): the awcodes richer-editor plugins, the
package `LinkPickerPlugin` (internal-path autocomplete modal), `HtmlPreservePlugin`
(div/span survival + the HTML source tab), the custom blocks
(`ButtonGroupBlock`, `NavigationCardGroupBlock`) and the shared toolbar. Override
`configureRichEditor()` in your PanelProvider subclass to change any of it.

**Button icons** — the button group's icon select offers arrows and chevrons
(`IconOptions`), drawn from the app's blade-icons set with the prefix `icon`. Offer more
icons of that set — a phone on a "Termin vereinbaren" `tel:` button, say — from a service
provider (name => label; they follow the defaults, repeated calls add up):

```php
Cms::registerButtonIcons(['phone' => 'Telefon', 'mail' => 'E-Mail']);
```

Each name needs its file in the set (`resources/icons/phone.svg`); a registered name
without its file is reported, and the button renders without an icon. A stored icon
name that is not offered renders no icon. `tel:`/`mailto:` buttons keep their classes and
icon once `RichText::render()` has hidden the address.

**Adding a TipTap extension** (preserve/render more custom markup): implement the PHP
side (`Tiptap\Core\{Node,Mark}` subclass — see `src/Tiptap/`), the JS side
(`resources/js/tiptap-extensions/*.js` built with `npm run build`, registered via
`FilamentAsset` + `loadedOnRequest()`, importing TipTap from `../tiptap-core.js`
rather than `@tiptap/core`), and expose both through a `RichContentPlugin`.
The demo's "TipTap extensions" HowTo shows a complete walk-through.

`Support\Content\RichText::render($content)` renders stored rich text (renderer +
shortcodes + spam-protected contact links) — use it in every frontend view.

---

## 8. Blocks

**Registration is code** — the package binds the `BuilderBlockRegistry` singleton from
`Cms::blocks()` (defaults to section/media/text/listing). Register the complete
ordered list (order = picker order) in a service provider; compose with
`Cms::defaultBlocks()` to keep the core set:

```php
// e.g. App\Providers\CmsServiceProvider::register()
Cms::registerBlocks([
    ...Cms::defaultBlocks(),
    \App\Support\Content\Blocks\hero\HeroBlock::class,   // yours
]);

// Optional per-site restrictions:
Cms::allowSectionChildren('my-site-key', ['text', 'media', 'listing']);
Cms::allowRootBlocks('my-site-key', ['section', 'hero']);
```

**A block class** implements `Support\Content\Blocks\Contracts\BuilderBlock` (usually via
`BaseBuilderBlock`, which contributes `richEditorWithSource()`, `optionHiddenFields()`,
`uploadDirectory()` and the shared item actions). Views: `blocks::{key}.preview` (panel
preview card) + `<x-block::{key}>` (frontend) — register an app view path or publish the
package views (`vendor:publish --tag=cms-blocks`) to override the core ones. Full
walk-through: the demo's "Custom blocks" HowTo.

**A block without a frontend view never reaches the site.** That is the rule, not a
side effect: `BuilderBlockRegistry::rendersInFrontend($type)` decides it, and both render
loops plus the navigation-context builder consult it. The package ships one such block —
`note` ("Notiz") — for editorial notes and for standing in where a template composes a
section itself (a slider, a filtered listing), so the builder is not simply empty there.
Add your own by registering a block and shipping only its `preview` view.

**Previews are per block, not per builder.** A block that declares `->preview(...)` renders
as a click-to-edit card; one that does not renders its form open. That holds in the page
builder too, so a top-level block gets whichever of the two suits it.

**Picker groups are per block, too.** A block class may name the heading the block picker
lists it under — what a block's category is in Gutenberg's inserter. Blocks without one
come first, then each group in the order its first block is registered; the core blocks
name none, since with a handful of blocks headings only add rows:

```php
class HeroBlock extends BaseBuilderBlock
{
    public function group(): ?string
    {
        return 'Kopfbereiche';
    }
}
```

`BlockBuilder::grouped()` turns that into Filament's named block groups; the CMS picker
renders them as Filament's own picker does (headings, columns, a search hiding empty groups).

**Lazy block forms (opt-in).** `Cms::enableLazyBlockForms()` (a service provider's
`register()`) has a block with a preview load its form only once it is edited. The builders
render every such form hidden behind its preview; as a lazy schema (Filament's
`lazyLoaded()`) it is a placeholder there until a click on the preview shows it. On the
demo's home page that halves the markup and starts three rich editors instead of twelve;
the first edit of a block costs one request. A form that fails validation loads, and
opens, by itself.

**The fragment block is opt-in** — `Support\Content\Blocks\fragment\FragmentBlock` (key
`fragment`, data `slug`) needs a fragment model and a place in `Cms::registerBlocks()`.
An app that carried its own copy of such a block (same key, same `slug` field) deletes it
and registers the package's: stored content stays as it is, so no migration is needed.
The package views win the `blocks::`/`<x-block::…>` lookup anyway — a stale app copy of
the views is silently shadowed.

**App blocks that stand in for something** (a live form, a consent-gated map, records
maintained elsewhere) build their preview from two package components, styled in
`builder.css` so no app theme is needed:

```blade
@php
    // A preview receives only the block's data — resolve the tenant yourself.
    $tenant = app(\Mmoollllee\Cms\Support\Tenancy\CurrentTenant::class)->get();
@endphp

<x-cms::block-placeholder icon="heroicon-o-tag" label="Wochenangebot">
    zeigt das neueste veröffentlichte Angebot
    <x-slot:actions>
        <x-cms::manage-link :link="\Mmoollllee\Cms\Filament\Support\ManagementLinks::forContentType('shop.offer', $tenant)" />
    </x-slot:actions>
</x-cms::block-placeholder>
```

`ManagementLinks::forContentType()` / `forFragment()` / `forFragmentSlug()` /
`forFragmentList()` return `url`/`label`/`icon` — or null when nothing manages the
target or the user may not open it (an inherited fragment is edited in its owner's
panel, so that tenant must be one the user may enter), and `<x-cms::manage-link>`
renders nothing then. It is click-through inside the otherwise click-dead preview
(`.fi-cms-manage-link`, formerly `.fi-cms-listing-manage`), and on a content or fragment
form with unsaved changes it asks before leaving (save first / don't save / stay) — any
page using `ManagesDrafts` or `CreatesDrafts` gets that for free (`ConfirmsLeaving`).
Only targets inside the panel are followed: a path on the current host or a tenant
domain the user may enter.

**Template embeds** — content a template renders besides the page's blocks is invisible
in the builder. Declare it per resolved view name (`*` = every page) and the content
form lists links to it beside the builder:

```php
Cms::templateEmbeds(['site.content.home', 'site.content.contact'], contentTypes: ['site.notice']);
Cms::templateEmbeds('*', fragments: ['opening-hours']);
```

`*` covers every type with a page of its own — a non-routable type (a notice shown
elsewhere) has no footer to embed anything in, so it only gets its own view's entries.

A template that lists the record's OWN children (`visibleChildren()`) declares them as
`children` — a section composed of its services, team members or downloads:

```php
Cms::templateEmbeds('site.content.section-downloads', children: ['site.download']);
```

They are linked like `contentTypes`, and for a type without a page of its own they also
decide where a record may live: its "Übergeordnete Seite" select offers only the pages
whose template lists the type, because under any other page the record saves, reads as
published and never appears. With exactly one such page, the form preselects it and keeps
the select out of the way; with several, it requires one. A record already filed
elsewhere keeps its parent as a choice until it is moved. Nothing narrows for a type with
pages of its own (it shows at its URL wherever it lives — an overview listing its
sub-pages stays a root page), while no page uses a listing template yet, for `*` (every
page lists them) or for `contentTypes` — a home page showing the newest articles,
wherever they live, says nothing about where articles belong. Only the panel form
narrows: imports and code that set `parent_id` themselves are not checked.

**Builders are built by one factory** — `Filament\Forms\BlockBuilder::make($statePath,
$tenant, $blocks, previews: …, sortableGroup: …, extraItemActions: …)` configures every
builder (icons, add labels, the scope-aware "Block-Optionen" gear, "Block kopieren",
the picker's clipboard entry and block groups, preview inline-editing, lazy block forms).
Improve it once, every builder everywhere updates.

---

## 9. Admin panel (`BasePanelProvider`)

Apps register a **thin subclass** (in `bootstrap/providers.php`):

```php
class PanelProvider extends \Mmoollllee\Cms\Filament\Providers\BasePanelProvider
{
    // Panel options fluently on the Panel, Filament-style: vite theme, path,
    // extra page discovery, plugins …
    protected function configurePanel(Panel $panel): Panel
    {
        return $panel
            ->viteTheme('resources/css/filament/theme.css')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages');
    }
}
```

Defaults the base already wires — override only to change:

| Hook | Default |
|---|---|
| `panelResources()` | catch-all content resource (`Cms::contentResource()`) + FragmentResource (when a fragment model is configured) + `coreResources()` + all site-extension resources |
| `coreResources()` | Redirects, 404-Log, LayoutPresets, Users |
| `panelPages()` | the package Dashboard |
| `tenantProfilePage()` | package page (branding/contact/SEO + spam questions when the Tenant uses `HasSpamQuestions`) |
| `tenantProfileNavigationItem()` | that page in the sidebar too, last in "Global" (sort 0, so the groups keep their order); `null` leaves it out |
| `configureRichEditor()` | the standard editor stack (§7) |
| `configurePanel(Panel)` | identity — your seam for `->path()`, `->viteTheme()`, discovery, plugins |

Also automatic: the `LoginResponse` → `TenantAwareLoginResponse` binding (host-aware
post-login redirect), tenant branding (name/logo/primary color), the menu-builder plugin
(locations from `Cms::menuLocations()`), the tenant middleware incl. persistent
`ResolveTenantFromHost`, and the local-env login prefill (`cms.dev_login`, env-backed).

**Time zone.** Every time is the app's (`app.timezone` — the apps read `APP_TIMEZONE`,
default `Europe/Berlin`): the pickers, the date columns, the engine's own sentences and the
form mails' `submittedAt()` show it, and it is stored as entered — nothing converts. Run the
MySQL/MariaDB session on a fixed zone (`'timezone' => env('DB_TIMEZONE', '+00:00')` in
`config/database.php`): `TIMESTAMP` columns then keep the written value, and a dump pulled
from the server reads the same on a Mac, whose `SYSTEM` zone would shift it.

### Defaults and inherited values in forms

A value that applies while a field is empty, a default or an inherited one, stands in the
field as its placeholder and is never filled in: gray means "this applies", black means
"this was entered here". The panel's own forms work this way. Do the same in yours with
`fallbackPlaceholder()` in place of `default()`. The macro comes with the CMS, from
[`mmoollllee/filament-fallback-placeholder`](https://github.com/mmoollllee/filament-fallback-placeholder),
whose README has the rules in full:

```php
// In a subclass of EditTenantProfilePage, a column of your own:
TextInput::make('emergency_phone')
    ->fallbackPlaceholder(fn (): string => $this->resolvedTextPlaceholder('emergency_phone')),

Select::make('tone')
    ->options(['info' => 'Info', 'warning' => 'Warnung'])
    ->native(false)
    ->fallbackPlaceholder('Info'),
```

- **Save the field empty and resolve the value where it is used**
  (`$tenant->resolvedSiteSetting('emergency_phone')`, `$data['tone'] ?? 'info'`). A later
  change of its source then still gets there. The column is nullable, the field not
  `required()`.
- **Show what applies without the field's own value**, never the stored one. The placeholder
  is in the page from the start, so it comes into view as soon as the field is emptied.
- **Write it as somebody would type it.** In a text field the right arrow key takes the
  placeholder over as the value, to change it instead of typing it all anew, and it then has
  to pass the field's validation.
- **An example or a hint is a plain `placeholder()`** and reads like one ("z. B. …",
  "Auswählen"). The arrow key leaves it alone.
- **A select shows the label of the option that applies and needs `native(false)`.** The
  browser's own select shows a placeholder in black, like a chosen option. A date field needs
  it as well: the browser's own shows no placeholder at all.
- **`default()` is for what can show no placeholder**: toggles, hidden fields, a value taken
  from the URL.

One default is stored all the same, the visibility of a new site: changing that default later
must not open or close the sites that are there.

### Access management (users & invitations)

Membership, invitations and the access list come from
[`mmoollllee/filament-tenant-access`](https://github.com/mmoollllee/filament-tenant-access).
`CmsServiceProvider::configureTenantAccess()` wires it to the CMS: models from the
`Cms` registry, `TenantUserRole` as the role enum, sites without an owner, the branded
`Mmoollllee\Cms\Mail\TenantInvitationMail`, and the accept link on each site's own
domain. **Apps configure nothing** — do not publish `config/tenant-access.php`; the CMS
sets it at register time.

The Users list answers one question — who can get into this site — so it lists members
**and** invitations that have not been accepted yet, in one table
(`InteractsWithTenantAccessTable`; rows are plain arrays keyed `member-{id}` /
`invitation-{id}`). Access is granted in three ways: **Mitglied einladen** (a signed mail
link — the normal route), **Direkt hinzufügen** (attach an existing account without mail;
superadmin only, since it needs a picker over the whole directory) and **Benutzer anlegen**
(admin picks the password). Removal follows the same split as `UserPolicy`:

| Action | Who | Effect |
|---|---|---|
| Entfernen | tenant admin | ends the `tenant_user` membership; account and other tenants untouched |
| Benutzerkonto löschen | superadmin | deletes the account — including its access to every other tenant |

Neither is ever offered on the acting user's own row, and a tenant admin cannot demote or
remove a superadmin (`UserPolicy::detach()`).

A pending invitation appears as its own row (address, role, "Eingeladen, gültig bis …")
with **Einladung neu senden** and **Einladung zurückziehen**. It is a `tenant_invitations`
row with a unique token, an expiry (`cms.invitations.expires_after_days`) and the role to
grant. The accept link is the package's signed route (`tenant-access.invitations.accept`,
path `/_invitation/{token}` — unchanged, so links already sent keep working — exempt from
the tenant-visibility gate: a members-only site is precisely the one whose invitees have to
get in). Signed in with the invited address it attaches immediately; signed out it routes
to the login or, when no account exists, to `Filament\Pages\Auth\Register` — **not an
open sign-up**: that page refuses any visit without a valid token and takes the e-mail from
the invitation, never from the form.

The tenant policy answers the three abilities the access list asks: `inviteMembers` and
`manageMembers` (admin of the site) and `assignMembers` (superadmin).

**App-side work for this release:** filament-tenant-access is not on Packagist, so every
app lists it next to the CMS's other private dependencies in `composer.json`:

```json
{ "type": "vcs", "url": "https://github.com/mmoollllee/filament-tenant-access" }
```

Nothing else — its migration is not needed (`tenant_invitations` comes from
`cms-migrations`) and its config is set by the CMS. Mail still has to be deliverable, and
the invitation mail is queued (`ShouldQueue`), so it needs a worker; without one it does
not fail, it simply never goes out.

**Every update:** `php artisan filament:assets`. The package's builder/revision CSS and
the TipTap extensions are registered assets, not part of the app's vite build, and
`composer update` does not republish them. Their cache-busting version is a content hash
({@see \Mmoollllee\Cms\Support\Assets\HasContentHashVersion}), so a republished file
reaches every browser — but only once it has actually been published.

The topbar **"Öffnen"** button (rendered before the global search) points at the frontend
page of the record currently open. Content models get this from `GeneratesPathAndSlug`;
any other model joins in by implementing the contract:

```php
class Event extends Model implements \Mmoollllee\Cms\Contracts\HasFrontendUrl
{
    public function getFrontendUrl(): ?string
    {
        return \Mmoollllee\Cms\Support\Content\FrontendUrl::forPath("/events/{$this->slug}");
    }
}
```

Returning `null` (no public page) makes the button fall back to the homepage.

> Tenant access in panel code: `Filament::getTenant()` is the panel-URL tenant,
> `app(CurrentTenant::class)->get()` the host-resolved one. In the panel they coincide
> (domain-keyed tenancy) — prefer `Filament::getTenant()` in resources/pages and
> `CurrentTenant` in engine/frontend code.

### Block previews in the panel

Previews render the frontend's classes in a context that has none of the frontend's
CSS. The package covers what it can reach; the rest is on the app theme.

**Media height** is capped by `builder.css` (a registered Filament asset, so it applies
with or without a vite theme). Without a cap the preview container has no height of its
own and a full-width image is as tall as its aspect ratio makes it.

The default is `clamp(12rem, 45dvh, 32rem)` — viewport-relative, because how much of the
page stays visible below a block depends on the editor's screen, not on ems. Override per
app, or scope it to a single block type:

```css
.fi-fo-builder-item-preview { --cms-preview-media-max-height: 32rem; }
```

Keep any replacement at or above **10rem**: the media block's preview carries a
`min-h-40` baseline, and a lower cap leaves the container taller than the image inside it.

**Layout-preset classes are invisible to Tailwind.** They live in
`layout_presets.classes`, so no source scan can find them — they need an
`@source inline(...)` safelist. The catch: the `media`, `listing` and `text` previews
render those same classes *in the panel*, so a safelist that only reaches the frontend
bundle leaves previews without the preset's rounding, row spans and height limits. Keep
the list in one partial and import it from both bundles, or the two drift apart silently:

```css
/* resources/css/site/_dynamic-classes.css — imported by app.css AND filament/theme.css */
@source inline("rounded-panel max-h-[50vh] row-span-2 …");
```

Two things a safelist cannot fix:

* **Hand-written classes.** A preset naming `.shell` or `.brand-cta` — defined in the
  site CSS, not generated by Tailwind — stays inert in the panel. Either import the
  partial that defines it into the panel theme, or accept that the preset has no
  preview effect. Importing a whole frontend base stylesheet is usually the wrong
  trade: its `body`/surface rules fight the panel.
* **Classes referencing app CSS variables.** `min-h-[var(--site-visible-height)]`
  compiles fine, but an undefined variable makes the declaration invalid at
  computed-value time and it drops out. Define a proportional stand-in on the preview
  container — the frontend value is typically viewport-based, which inside a builder
  item would be absurd:

  ```css
  .fi-fo-builder-item-preview { --site-visible-height: 20rem; }
  ```

---

## 10. Frontend views & JS

### CSS & HTML standard (every consumer follows this)

The panel is where editors judge how a page will look — builder previews and the
RichEditor are styled by the **app's own frontend CSS**. That only works if site and
panel agree on where the brand comes from. The contract:

**1. One token file per app** — `resources/css/site/_design-tokens.css`, a Tailwind
`@theme` block. It is the *only* place a brand value is written down, and it is the
build-time default the utilities (`bg-primary`, `rounded-card`, …) are generated from:

```css
@theme {
    --color-primary: #0075a7;      /* the brand, once */
    --color-surface: var(--color-primary);
    --color-muted-text: var(--color-secondary);
}
```

**2. The engine owns the tokens at runtime.** `Support\Branding\SiteTokens` derives the
palette from the tenant's `primary_color` and writes the same set twice — onto the
frontend `<body>` and into the panel `<head>`. A color change in the CMS therefore needs
no rebuild, and previews follow the SELECTED tenant instead of a build-time constant:

```blade
{{-- <x-site.layout> does this for you; an app with its own shell must add it --}}
<body class="site …" style="{{ \Mmoollllee\Cms\Support\Branding\SiteTokens::inlineStyle($tenant) }}">
```

**3. The panel theme imports the same site CSS as the frontend bundle** — tokens,
components and the safelist — so previews render like the website:

```css
/* resources/css/filament/theme.css */
@import '../site/_design-tokens.css';
@import '../site/buttons.css';   /* … the same list app.css imports */
@import '../site/_dynamic-classes.css';
```

**4. Database classes go in the safelist.** Layout-preset classes live in
`layout_presets.classes`, where Tailwind cannot scan them: list them in
`site/_dynamic-classes.css`, imported by BOTH bundles. `menu_items.classes` is
the second such source — the menu builder offers it as free text and its own
placeholder suggests utilities, so either safelist what editors are meant to use
there or keep the field to theme classes the stylesheet defines by hand
(`flyout-btn--cta` and friends). A utility typed into it and never scanned
produces a class attribute that does nothing, in every environment, silently.

**5. No brand values outside the token file.** A second `--color-primary` in another
stylesheet, or a hardcoded hex in a component rule, is exactly how a panel ends up
showing another project's colors.

**6. Style the shared component classes, not an app-specific wrapper.** Blocks and rich
text emit `.btn`, `.card`, `.richtext`, the layout-preset classes. Rules must hang off
*those*. CSS scoped behind a project wrapper (`.myproject .btn { … }`) never applies
inside the panel, which has no such wrapper — the previews then fall back to whatever the
shared component CSS says. Element-level typography still needs a scope, or it would
restyle the whole admin UI: use `:is(<your shell class>, .richtext) h2`, which covers the
site and every rich-text surface (the RichEditor content carries `richtext`, so do the
block previews).

**Two traps this cost us a production frontend to learn:**

- **Never match shared class names with a substring selector.** `[class*="btn-"]` looks
  convenient for button variants — it also matches Filament's own `fi-btn-color-primary`
  and `fi-btn-size-md`, so the moment the brand layer reaches the panel, *every* admin
  button turns into a site button. List the variants, or rely on the base class the markup
  always carries (`btn btn-primary`).
- **Do not adopt a wrapper class the app does not already carry.** The package shell
  (`<x-site.layout>`) emits `site` and its own CSS is written for it — but an app running
  its own shell has its own class, and renaming that body class to `site` to "follow the
  convention" silently activates every `.site …` rule in the app's shared layer, including
  ones written for a different markup: `.site img, .site figure { max-height: 100%;
  object-fit: contain }` resizes or collapses images. The shell class belongs to whoever
  wrote the shell; only the component classes are shared.

**7. Verify with geometry, not just colours.** When you re-scope a stylesheet, diff the
*computed* styles of both states — and include `width/height/max-height/object-fit` plus
`getBoundingClientRect()`. A colour-only comparison passes while images silently collapse.

**8. One bundle serves every tenant — scope a site-specific rule with `data-site`.** Both
sites of an install load the same `app.css`, so a rule written while looking at one of them
reaches all of them. `<x-site.layout>` puts the tenant's `site_key` on `<body>` for exactly
this, and it is on the body rather than the page shell because the floating header and its
flyout render outside that shell:

```css
/* the greyed-out active entry is this site's design decision, not a fix */
[data-site='acme'] .flyout-btn.is-active { … }
```

Reach for it only for *design* differences. A fix belongs in the shared layer, and every
rule that gets a scope it did not need is a fix the other sites silently stop receiving —
which is the same mistake as the wrapper-scoped rules in point 6, one level up.

Checklist for a new (or migrated) project: token file with the real brand · panel theme
imports the same site CSS · shell emits `SiteTokens::inlineStyle()` · DB classes
safelisted · no brand value declared twice · no wrapper-scoped component rules ·
site-specific rules scoped with `data-site`.

### Views

The package ships brand-agnostic fallbacks (standalone + onepager shells, content/page,
branded 404/500, header partials, `<x-site.*>` components). Resolution order: app views
(`resources/views/…`) → package fallbacks; publish to customize:

```bash
php artisan vendor:publish --tag=cms-frontend        # shells, partials, errors
php artisan vendor:publish --tag=cms-site-components # <x-site.*> design components
php artisan vendor:publish --tag=cms-blocks          # block views
```

Site-specific overrides win over both: `{site_key}/errors/404.blade.php`,
`{site_key}.content.page`, ….

**Menu panel.** `<x-cms::site.menu-panel>` is the menu a burger opens: a modal
`<dialog>` at full height on the right, opened with `showModal()`, so the browser keeps
focus in it, closes it on Esc, makes the page behind inert and hands focus back to the
button. It follows `menuOpen` of the shell's Alpine scope — `siteOnepager`,
`siteChildNavigation`, or any scope with `menuOpen` and `closeMenu()` — so the button
calls `toggleMenu()`, and an onepager link closes the panel on its way to its section.
Extend it instead of copying it:

```blade
<button type="button" aria-controls="site-menu" x-bind:aria-expanded="menuOpen ? 'true' : 'false'" x-on:click="toggleMenu()">Menü</button>

<x-cms::site.menu-panel :section-links="$sectionLinks" :legal-links="$legalLinks" class="acme-menu">
    <x-slot:brand>…logo next to the close button…</x-slot:brand>
    <nav>…entries of your own; left out, the flyout's…</nav>
    <x-slot:footer>…phone, social…</x-slot:footer>
</x-cms::site.menu-panel>
```

The attributes land on the `<dialog>`; style it through `.menu-panel`,
`.menu-panel__header`, `__brand`, `__close`, `__body`, `__footer` and `::backdrop`, and
set its width with `--menu-panel-width`. It stays clickable inside a floating header that
lets clicks through (`pointer-events: none`). Without a default slot it renders the
flyout's entries (`partials.header-flyout` with `$embedded = true`: the panel opens and
sizes it, not the flyout itself).

### Frontend JS runtime

The shells and the floating header bind against Alpine components the package ships as
plain ES modules (`resources/js/frontend/`) — **not** published copies: the app imports
them from the vendor dir (same pattern as the consent-control runtime), so fixes reach
every site via `composer update`:

- **`siteOnepager`** — section lazy-loading via `/_content` (each injected section
  dispatches a bubbling `cms:section-loaded` event for app hooks), scroll-synced
  URL/title/indicator, anchor + history handling. **Architecture only** — no visual
  behavior ships here. It also holds the reading position when a section ABOVE the
  active one grows past its placeholder (`anchorSectionsOnLoad()`): a deep link
  scrolls to its section before the earlier ones have loaded, and one of them
  turning out to be several viewports tall would otherwise carry the visitor off
  into a section they never asked for. It corrects the MEASURED residual (how far
  the active section actually moved), not the summed height changes — so where
  the browser's own scroll anchoring already did the work, or `handleResizeFrame()`
  did, it is a no-op instead of a second correction. The active section is the one
  covering the reading line — the middle of the screen, moving on to the top and the
  bottom edge through the first and last half screen of the page — so a section
  taller than the screen stays active while it is read, however small its
  neighbours (sections in the height of their content, small placeholders). The
  section a navigation lands on (a deep link, back/forward, a menu link once its
  smooth scroll got there) stays active until the page is scrolled on — by the
  visitor or by a script, such as an app's own code or a browser test calling
  `window.scrollTo()`. A tap or key press that scrolls nothing, the browser's scroll
  anchoring and the drift correction do not count: they never pick another section,
  nor move the reading position the drift correction holds. While a menu link's
  smooth scroll is under way, the page names the section on screen, as on any scroll
  (the viewport hooks see the same), and the scroll lands on its target even where
  sections on the way load and grow: a section above the target changing height aims
  the scroll anew, and the browser's scroll anchoring is off for the page while it
  runs (in WebKit an anchoring adjustment as the scroll sets off ends it on the
  spot). Should something else stop the scroll short of its target
  (the visitor, a script), the page goes on naming the section on screen.
  Keyboard focus keeps its place: the opening jump leaves a section that already
  is where it would land alone (Chromium starts the tab order at whatever
  `scrollIntoView()` scrolled to, and the first Tab skipped the header), and a
  placeholder holding focus hands it to its section once that loads (focus fell
  back to `<body>`).
- **`siteChildNavigation`** — breadcrumbs, local-section tracking + flyout state on
  standalone pages. It takes over links to an anchor on the same page (to scroll below
  the header) and hands keyboard focus to the target as the browser's own jump would:
  a skip link (`<a href="#inhalt">` to `<main id="inhalt" tabindex="-1">`) moves the
  next Tab into the content. A target without a tabindex of its own is focusable for
  that once.
- **`installSpamprotect()`** — opens the spam-protected contact links of rich text
  (`href="#"` + `data-spamprotect-token`, see `SpamprotectHtml`), wherever and whenever
  they arrive: it listens on the document, so a phone button in a section the onepager
  loads later works too. Importing the runtime calls it, ahead of Alpine: the links open
  while Alpine's chunk is still loading. Drop the app's import of
  `vendor/yannkuesthardt/laravel-spamprotect/resources/js/spamprotect.js` — it binds the
  links present at DOMContentLoaded only; while it stays, the links it bound are left to
  it. An app without the runtime imports `installSpamprotect` from
  `resources/js/frontend/spamprotect.js` and calls it once, not in `alpine:init`.
- **`siteHeadroom`** — opt-in for an app's own sticky header: hides it on the way
  down, brings it back on the first small scroll up, and keeps a keyboard-focused
  header in view without scrolling the page. It only tracks `headerHidden`; the
  template applies the hiding class and wires `onWindowScroll()` / `onFocusIn()`
  (markup example in `resources/js/frontend/site-headroom.js`). No package view uses
  it. Apps without `registerCmsFrontend()` import the module on its own.

```js
// resources/js/app.js
import { registerCmsFrontend } from '../../vendor/mmoollllee/filament-cms/resources/js/frontend/index.js';

document.addEventListener('alpine:init', () => {
    registerCmsFrontend(window.Alpine);
});
```

#### Livewire and Alpine

Livewire brings an Alpine of its own, so a page that uses it must not load another. The
bundle decides by `window.livewireScriptConfig`: set, it starts Livewire with the Alpine
in it; not set, the smaller standalone Alpine.

```js
// resources/js/app.js
if (window.livewireScriptConfig) {
    import('./livewire-boot').then(({ startLivewire }) => startLivewire());
} else {
    import('alpinejs').then(({ default: Alpine }) => {
        window.Alpine = Alpine;
        Alpine.start();
    });
}
```

```js
// resources/js/livewire-boot.js
import { Livewire, Alpine } from '../../vendor/livewire/livewire/dist/livewire.esm';
// Asks in German whether to load an expired page anew. After Livewire, which it hooks into.
import '../../vendor/mmoollllee/filament-cms-core/resources/js/expired-page.js';

export function startLivewire() {
    window.Alpine = Alpine;
    window.Livewire = Livewire;
    Livewire.start();
}
```

The second import is the script every panel page has as well
([section 11](#11-vendored-filament-view-overrides)). Without it, a visitor whose form has
expired is asked in English.

`<x-site.layout>` sets the config on every page that rendered a Livewire component, so a
view need not push `@livewireScriptConfig` for a form of its own or one in a block. The
onepager shell sets it on every page: its forms arrive later, with their sections. An app
with its own shell includes the partial before `</body>`:

```blade
@include('cms::partials.livewire-script-config')
```

With the config set, Livewire injects no script of its own: a bundle that does not start
Livewire leaves the form dead.

#### Extension hooks — where brand behavior plugs in

Visual frontend behavior (scroll-hint pills, hero-logo fades, measured header
fitting, progress bars, …) is **app territory**. The core exposes three hooks and
calls them at guaranteed lifecycle points; apps layer mixins over the components via
override factories (their members are merged over the package component, so each
name wins wholesale):

- `updateViewportState()` — empty in core; called at init, after every lazy section
  injection, in the `goToSection()` rAF, every scroll frame and every resize frame.
- `showLogo()` — `true` in core; the floating header binds its logo opacity to it.
- `onResize()` — core runs only the rAF'd scroll-drift correction
  (`this.resizeFrame()`). Overrides that cache viewport geometry reset their caches
  here and **must** end with `this.resizeFrame()`.

```js
registerCmsFrontend(window.Alpine, {
    onepager: (el) => ({
        ...scrollHintsMixin(),                 // app-owned modules
        ...heroLogoMixin(),
        updateViewportState() {                // define collision-prone hooks ONCE
            this.updateHeroLogoVisibility();
            this.updateScrollHints();
        },
    }),
    childNavigation: () => ({ ...headerBarMixin() }),
});
```

Compose multiple mixins into ONE override object per component — the merge is a flat
member set, so `updateViewportState`/`onResize` must be defined exactly once (by the
composing module, not the mixins). A typical app keeps one module per behavior in
`resources/js/site/` (`onepager`, `scroll-hints`, `hero-logo`, `header-bar`, `scroll-store`),
next to its own `resources/views/frontend/onepager.blade.php` and
`resources/views/partials/` header copies.

View contract of the fallback onepager shell (`frontend/onepager.blade.php`):
sections carry `.onepager-section` +
`data-path/-loaded/-title/-label/-navigation[/-anchor]`, the root carries
`data-content-endpoint`, and `<body>` carries `class="site"` plus
`data-site="{site_key}"` — an app that publishes its own shell has to keep both:
without the class every `--site-*` custom property is undefined, and without the
attribute every `[data-site='…']` rule in the shared bundle stops matching. Both
fail silently and visually rather than with an error. The fallback floating header is **self-contained** (inline
SVG icons, tenant logo via `resolvedMainLogoUrl()` — no app blade-icon sets needed)
and binds only core members plus `[data-role="header-indicator"]` /
`nav[data-role="header-breadcrumbs"]` / `.logo-link` / `.nav-menu-btn` as styling and
extension hooks. Everything beyond that (pills markup + `x-ref`s, measurer spans,
`x-init="initHeaderBar()"`, `$store.scroll` bindings) belongs to app view copies —
publish the starting points via `php artisan vendor:publish --tag=cms-frontend`.
`tests/Feature/FallbackShellRenderTest.php` pins this brand-agnostic contract.

`<x-site.favicon>` ships as a brand-agnostic fallback: it emits a single icon
link from `favicon_path` with branding inheritance (apps with full icon sets —
sizes, apple-touch, manifest — override it, guarded by
`tests/Feature/FaviconFallbackTest.php`).

#### SEO head — meta overrides & extension seams

`<x-site.seo-head>` renders the complete, brand-agnostic SEO head for every
project: canonical URL, robots, Open Graph / Twitter Card and JSON-LD
(Organization + BreadcrumbList). It honours the `SeoFields` kit's `meta.*`
overrides out of the box — `seo_title` (also used by the layout `<title>` via
the shared `SeoHead::title()` source), `seo_description`, `og_image_url` and
the `noindex` toggle (rendered as `<meta name="robots" content="noindex, follow">`).

Project-specific SEO rules plug into seams on two levels instead of copying
the view:

**Type-owned rules → the blueprint.** When the rule is a property of the
content type itself, override `noindex()` in that type's blueprint — the rule
lives next to the fields it reads and ships with the type:

```php
// app/Sites/{Site}/{Type}/Blueprint.php
public function noindex(Content $content): bool
{
    return data_get($content->payload, 'is_vergeben') === true;
}
```

**Cross-cutting rules and extra JSON-LD → the SeoHead registry**
(`Mmoollllee\Cms\Support\Seo\SeoHead`), registered in a service provider's
`boot()` — for rules that span content types or depend on tenant/environment
state:

```php
use Mmoollllee\Cms\Support\Seo\SeoHead;

// Force noindex beyond the editorial toggle and the blueprint signal:
SeoHead::noindexWhen(fn (?Content $content, Tenant $tenant): bool
    => $tenant->isStagingDomain());

// Emit additional JSON-LD blocks (return null to skip for a page):
SeoHead::addSchema(fn (?Content $content, Tenant $tenant): ?array => [
    '@context' => 'https://schema.org',
    '@type' => 'LocalBusiness',
    'name' => $tenant->displayName(),
]);
```

Resolution order of `SeoHead::isNoindex()`: editorial `meta.noindex` toggle →
the content type's `ContentBlueprint::noindex()` → registered
`noindexWhen()` rules; first hit wins.

Rules receive the current content (nullable — error pages) and the resolved
tenant; every registered schema is encoded with the hardened JSON-LD flags
(`JSON_HEX_TAG` keeps `</script>` breakouts inert). `SeoHead::reset()` clears
the seams in tests. A full app-side view override of
`components/site/seo-head.blade.php` remains the last resort — it forfeits
central updates, which is exactly the drift these seams exist to prevent.
When adding JSON-LD anywhere, build the schema arrays inside a `@php` block —
a literal `'@context'` in template text is compiled as Blade's `@context`
directive (Laravel 12) and corrupts the key. Guards:
`tests/Feature/SeoHeadFallbackTest.php` (brand-agnostic contract) and
`tests/Feature/SeoHeadExtensionTest.php` (meta overrides + seams).

Fallback UI strings are translatable (`lang/de` + `lang/en`, namespace `cms::`,
publish tag `cms-lang`); the app locale (`APP_LOCALE`) picks the language.

---

## 11. Vendored Filament view overrides

The package replaces Filament's builder rendering with two vendored views
(`resources/overrides/filament-forms/`): `cms-filament-forms::components.builder` and
`…builder.block-picker`. They carry the four builder UX features that have no Filament
extension point: inline preview editing, the inactive-block UI, the picker's "Aus
Zwischenablage" entry and the block-option badges in the row header. The picker also heads
its blocks with Filament's block groups, as Filament's PHP picker does and its Blade view
does not (the builder view reads them with the protected `getBlockGroup()`, which the drift
test guards as well). Everything else lives
in PHP and survives Filament updates: the options gear and headings here, copy & paste and
drag & drop between builders in `mmoollllee/filament-builder-extensions`
(`CopyItemAction`/`PasteItemAction`, `->transferGroup()`) — the picker entry only runs the
paste action the builder registers.

Since Filament 5.7 the builder has **no vendor Blade view** — it renders PHP-side via
`Builder::toEmbeddedHtml()`. The package re-enters the classic view path by pinning the
view name on every CMS builder (`->view('cms-filament-forms::components.builder')` in
`BlockBuilder::make()`); the overrides are a view namespace of their own, and the view
renders its picker from it (`<x-cms-filament-forms::builder.block-picker>`). A path in
front of `filament-forms` would not do: since Filament 5.12 such a path counts as a
published override of the embedded views and would give every Builder in the app, host
builders included, the CMS's view.

The builder view is a Blade translation of the **filament v5.12.3**
`toEmbeddedHtml()`/`generateBlockPickerHtml()` markup, the picker a vendored copy of the
still-existing vendor view — every divergence wrapped in `cms:start`/`cms:end` markers.
What `toEmbeddedHtml()` leaves to protected helpers (the reordering component, the
screen-reader position texts) the view asks of the field itself, so that markup stays
Filament's. The CMS therefore requires `filament/filament` `^5.12.1`: the view calls
`generateReorderingDescriptionHtml()` (named so since 5.12.0) and leaves the reordering
attributes to the move and reorder actions, which carry them since 5.12.1 — the release
that also closes Filament's security advisories of November 2026.
`Builder::getItemStateSnapshot()`, which the block options read, came with 5.11.1.
`tests/Feature/FilamentViewOverrideDriftTest.php` hashes those vendor sources (method
source + picker file) — when a Filament update changes them, the test fails with
re-vendoring instructions (translate/copy the vendor changes, re-apply the marked
blocks, update the hash). Nothing drifts silently.

Filament 5.11 loads the builder's Alpine component asynchronously, as it does a rich
editor's. An update that reaches the page before it has loaded would morph the waiting
builder in Alpine's clone mode and fill the console with "builderFormComponent is not
defined". `resources/js/async-morph-guard.js`, a plain script on every panel page, keeps
Livewire from morphing an element whose component is still loading: async-alpine
initialises it, and the next update morphs it as usual.

Filament asks for some things in parallel to the page's other calls: the files of an
upload field as it appears, the options of a select. The answer also carries the page's
state from when the call left, and Livewire takes that over whether or not something newer
arrived since; and while such a call is the oldest one under way, the page's other calls no
longer wait for each other. On a slow connection, that undid what had happened meanwhile,
mostly without a word: a dialog closed without saving, a deleted block was still there after
saving, the settings wrote back the values from before the last save.
`resources/js/stale-answer-guard.js`, another plain script on every panel page, keeps the
newer state; what the call asked for still arrives. A project's own parallel calls
(`wire:click.async`, `#[Async]`) are treated alike: what one of them changes on the page is
lost if the page had another call under way meanwhile. A workaround while
[livewire/livewire#10925](https://github.com/livewire/livewire/pull/10925) is open: it can
go once `tests/Browser/PanelStaleAnswerTest.php` passes without it, all but the last test.

A deploy can change what Livewire takes from a page, and a session ends at some point. The
server then refuses the calls of a page still open (419), and Livewire asks in English
whether to refresh it. `resources/js/expired-page.js`, the third plain script on every panel
page, asks in German. The rest stays as Livewire does it: the page asks once, and whoever
declines keeps it with everything typed there, while it stops polling. Public pages have it
from the app's own bundle ([Livewire and Alpine](#livewire-and-alpine)).

## 12. Media library (optional)

With `ralphjsmit/laravel-filament-media-library` installed (commercial — install steps
in the [README](../README.md#optional-media-library-mediathek)), the engine wires a
per-tenant media library automatically; without it, every media field is a classic
tenant-scoped `FileUpload`. All wiring gates on
`Mmoollllee\Cms\Support\Media\MediaLibrary::enabled()`.

**Registry knobs** (app service provider, like every other `Cms::` option):

```php
Cms::disableMediaLibrary();                      // classic uploads even when installed
Cms::useMediaDriver(MyDriver::class);            // extend CmsMediaLibraryDriver: scope, disk,
                                                 // conversions, accepted types
Cms::useMediaItemModel(MyItem::class);           // must extend the plugin's MediaLibraryItem
Cms::useMediaDisk('media-library');              // e.g. a private disk with an own
                                                 // media-library.url_generator (policy-gated serving)
Cms::useMediaFolderNames([                       // rename the default per-tenant folders
    MediaFolders::BRANDING => 'Marke',
    MediaFolders::PAGES => 'Inhalte',
    MediaFolders::DOCUMENTS => 'Downloads',
]);
Cms::registerMediaReferenceKeys(['portraits']);   // own media fields whose key does not
                                                 // read as one (see "Where files are used")
Cms::registerMediaReferenceSources([             // own models that store item ids
    TeamMemberMediaReferences::class,            // (contract MediaReferenceSource)
]);
```

**Conversion budget** (`config/cms.php`, all env-backed) — how much disk each upload
costs. Every library image carries five conversions plus one srcset candidate per
responsive step, so these two values decide whether media occupies its own size or
twenty times it:

```php
'media' => [
    'max_width' => 1920,   // CMS_MEDIA_MAX_WIDTH — cap for `responsive` (Fit::Max, never
                           // upsized). Candidates derive from that file, so the cap
                           // bounds the whole srcset. 0 = vendor default (uncapped).
    'format' => 'webp',    // CMS_MEDIA_FORMAT — `responsive`/`800`/`400`/`thumb` and,
                           // by inheritance, every srcset candidate.
    'og_format' => 'jpg',  // CMS_MEDIA_OG_FORMAT — separate on purpose: messenger
                           // link-preview crawlers still lag on WebP.
    'max_upload_size' => 128 * 1024 * 1024, // CMS_MEDIA_MAX_UPLOAD_SIZE — see "Uploads"
    'private' => true,     // CMS_MEDIA_PRIVATE — see "Private media library"
],
'video' => [
    'recompress_threshold' => 10 * 1024 * 1024, // CMS_VIDEO_RECOMPRESS_THRESHOLD — see "Uploads"
    'max_bitrate' => 8000,                        // CMS_VIDEO_MAX_BITRATE, kbit/s — see "Uploads"
    'quality' => 'medium',                        // CMS_VIDEO_QUALITY: high | medium | low
],
```

**The image driver has to survive that budget.** Spatie defaults to GD
(`IMAGE_DRIVER`, `config/media-library.php`), which decodes an image UNCOMPRESSED into
PHP's memory: a 4000x3000 camera photo is roughly 48 MB per copy, and a conversion holds
source and target at once. On the usual 128M limit a `media-library:regenerate` over real
uploads dies part-way through with `Allowed memory size … exhausted` in `GdDriver`. Set
`IMAGE_DRIVER=imagick` wherever the extension is available — it manages its own buffers
outside PHP's limit — and raise `memory_limit` where it is not.

Images the pipeline cannot rasterize — SVG and ICO — get no conversions at all: Spatie's
SVG generator draws a file at its viewBox size for every conversion (an 11223×7203 logo
took about 17 s and more memory than a queue worker has), and nothing would serve the
result — `MediaUrlResolver` and the Mediathek show the original. An SVG uploaded before
keeps its old derivatives on the disk, and their flags and srcset on its row, until
`cms:media:prune` deletes them; it is served from the original either way. PDFs and videos keep the vendor's four frontend
conversions (a video's stills are its `thumb` and `responsive`).

Both affect NEW conversions only. To apply them to existing media:

```bash
php artisan media-library:regenerate    # rewrite conversions + srcset in the new format
php artisan cms:media:prune --dry-run   # review what the old format left behind
php artisan cms:media:prune             # delete it
```

`cms:media:prune` compares the disk against what the media rows actually name, so it
also catches `{id}/` directories whose row is gone, and private `{id}-{token}/`
directories that are no longer their row's current one. It leaves a legacy `2020/01/…`
upload tree in place (a year looks exactly like an id) and reports it instead.

**Uploads** — the CMS sets 128 MB as the default limit (`cms.media.max_upload_size`) for
the library (Spatie `media-library.max_file_size`, also what the picker shows) and for
Livewire's temporary uploads (`livewire.temporary_file_upload.rules`), and gives a
Livewire upload 30 minutes instead of 5 before its signed URL expires. Whatever the app
configured in those keys itself stays — except a value still equal to the vendor default
(10 MB, 5 minutes), which reads as not decided; an app that wants exactly that sets
`cms.media.max_upload_size` to it. The size takes bytes or php.ini's notation
(`CMS_MEDIA_MAX_UPLOAD_SIZE=256M`). Two limits sit outside the package and must be
raised on every server, or big uploads fail with an opaque "failed to upload":

```ini
; php.ini (FPM)
upload_max_filesize = 128M
post_max_size = 130M
```

```nginx
client_max_body_size 130m;
```

**Videos** are converted once, on upload ([FEATURES](FEATURES.md#media--video-conversion)):
every container but MP4, WebM and Ogg; an MP4 when `ffprobe` finds its video is not
H.264, wider than 1920 px, or it is above `cms.video.recompress_threshold` (10 MB) at a
bitrate above `cms.video.max_bitrate` (8000 kbit/s) — a camera's recording, not what the
recipe makes of ordinary footage, so a copy of a converted video is not encoded again.
WebM and Ogg stay as uploaded. Without `ffprobe` the size decides alone (and the failure
is reported). `ConvertLibraryVideo` runs in the queue for up to 10 minutes, so the
worker needs `--timeout=600` (or more) and the queue connection a `retry_after` above
that — the default 90 s would start the same encode again while the first is still
running. `ffmpeg` and `ffprobe` must be reachable for the worker's CLI PHP. A
replacement the editor uploads while a conversion finishes wins: the swap of an item's
file waits for the other (a cache lock, so the cache store has to be shared between web
and worker on more than one server). The site-wide preset is `cms.video.quality`; the
media block's per-block quality/audio choice only applies to legacy path-based uploads.

**Where files are used** — the Mediathek's file info lists every use of a file, and a
used file cannot be deleted (single, folder or bulk; the dialog shows the uses instead
of a confirm button). Both read the stored content through `MediaReferences`: blocks,
page header and SEO of contents, fragments, tenant branding and rich text, applied
versions and draft stashes alike, plus the links of menu items and redirects. A file
linked by its URL counts as well. A picker saves a bare id, so ids count only under a
key named like a media field — the CMS's own fields all are: `image`, `hero_image`,
`image_path`, `image_id`, `gallery`, `team_photo`, `file`, `downloads`,
`product_datasheet`, camelCase (`heroImage`) too, and German ones also as the end of a
compound: `galerie`, `titelbild`, `masszeichnung`, `datenblatt`, `firmenlogo`,
`pdf_datei`, … Flags and counts never count (`is_video`, `show_image`, `zeige_bild`,
`max_files`, `anzahl_bilder`). Other names register via
`Cms::registerMediaReferenceKeys()`. **An app block that keeps its media
under another name must register it**, or its pictures can be deleted while in use —
`MediaField` checks that when it builds the picker: outside production a key the
Mediathek does not read throws (`MediaField::image('hero')` → name it `hero_image`, or
register `hero`), in production it is reported once per process.

A picker saves no file that is gone: one deleted after the form was opened fails
validation („Die gewählte Datei wurde inzwischen gelöscht"), and an id a file deleted
long ago left behind drops out when the form loads — the picker showed nothing for it,
and the page showed nothing either. Revisions do not keep a file from being deleted
(with dozens kept per page, hardly a file could go); restoring one whose files were
deleted since warns about them, and the page stays empty in their place.

What a block switched off in its options holds is still a use — the block may come back
— but not a shown one: the list says „ausgeblendet". Only `blocks`, `payload` and `meta`
of a content are read (plus the draft stash), and they must keep a JSON-storing cast; an
id in a column of its own goes under `payload`, or gets a source. The file info answers
from a cache that every write through the CMS renews; what only an app's own source
sees shows there after at most five minutes. The delete protection always reads afresh.

Item ids stored outside contents, fragments and tenants — an app model of its own — need
a source:

```php
final class TeamMemberMediaReferences extends \Mmoollllee\Cms\Support\Media\References\ScansRecords
{
    public static function mediaUsagesForTenants(Collection $tenants): iterable
    {
        foreach (TeamMember::query()->whereIn('tenant_id', static::tenantKeys($tenants))->get() as $member) {
            yield from static::usages(
                owner: $member,
                label: $member->name,
                appliedIds: array_filter([(int) $member->portrait_id]),
                draftIds: [],
                live: $member->is_published,
            );
        }
    }
}
```

Code that deletes items on purpose — removing a whole tenant, say — wraps the delete in
`MediaDeletionGuard::withoutProtection(fn () => …)`; anything else gets a
`MediaItemInUse` exception before a single file is removed.

**Private media library** (`cms.media.private`, on by default) — nobody finds a library
file by counting up ids. New files are stored under `{id}-{token}/` (24 random
characters) instead of `{id}/` and keep that directory for good: publishing, taking a
page offline or swapping an image moves nothing. A file's link becomes known once a page
shows it and stays valid after that — this hides what was never shown, it does not take
back what was.

Files uploaded before still sit in `{id}/`. After updating, move them once:

```bash
php artisan cms:media:secure --dry-run   # every file that would move, with its old address
php artisan cms:media:secure             # move it (--tenant=<id|site_key> for one tenant)
php artisan cms:media:secure --keep=12,15   # … but leave these media where they are
```

- A file a published page shows right now keeps its `{id}/` URL — visitors may hold it
  (a bookmark, a search result, a mail). A page of a tenant open to its members only does
  not count as published. Run the command again later to move what no page shows any more.
- Everything else moves, also what only a scheduled page uses: pages store item ids and
  build the URL on every render.
- A moved file loses its old address — also for other sites, newsletters or mails that
  link it. The dry run lists every file it would move with that address: check them
  against the web server's access log, and keep a file linked from outside with
  `--keep=<media id>`. A redirect from the old address would undo the point of moving.
- Links stored as text in the CMS's tables — a PDF linked in the text, a URL pasted into a
  button, a menu item, a redirect, a draft stash, a version — are rewritten to the new
  directory: links to the moved file by its exact name (percent-encoded or JSON-escaped
  alike, MySQL's spelling of a version included) and to its conversions. Links in an
  app's own tables are not. A link pasted later from an old page is found on the next run.
- An `{id}/` that also holds files of something else (an imported file beside the
  media's, an `{id}/01/…` tree) gives up only the media's own files; links to the rest
  stay as they are.
- One run at a time; a second one stops with a message.

What it is not: access control. Whoever has a link — an editor who copied it, a visitor
while the page was live — can open the file. A file that has to stay confidential needs a
download route that checks a login. A full-page cache or CDN in front of the site may
serve pages with the old `{id}/` links for a while after the move. The disk must not list
directories (Laravel's `public/.htaccess` and nginx's defaults do not).
An app with its own `media-library.path_generator`, or one registered for the library
model, keeps it, and the feature stays off. Switching it off only stops NEW tokens: files
that have one keep being found.

**Replaced files** (`ReplacedMedia`) — a file that replaces another in the Mediathek gets a
directory of its own, and the old file is deleted. The new media row remembers the
addresses of all files before it, and `RedirectReplacedMedia`, a global middleware,
redirects them (302) to the item's current file. So any address copied from the Mediathek
is a permanent one, for a link in the text as for a flyer's QR code.

- It works from the update on: what was replaced before left no record, so a link that is
  dead already has to be set anew.
- The web server has to hand requests for missing files to Laravel, as Laravel's
  `public/.htaccess` and its nginx example (`try_files $uri $uri/ /index.php?$query_string`)
  do. An nginx `location` for `.pdf` or images that answers 404 itself keeps them from it.
- The disk's URL has to be on the site's own host (`/storage`), not a bucket's.
- Only the exact address leads on — directory with token and file name; for a file from
  before the private library, id and file name. Deleting the item ends its addresses.
- An app with its own path generator for the library keeps its own addresses, and this
  stays off.

**Blurred placeholders** come from `BlurredPlaceholderGenerator`, bound in place of the
library's stock generator unless the app configured its own under
`media-library.responsive_images.tiny_placeholder_generator`. Placeholders generated
before it may still carry the source photo's metadata; rebuild just those — conversions
and srcset candidates stay untouched:

```bash
php artisan cms:media:placeholders --dry-run   # list the missing or metadata-laden ones
php artisan cms:media:placeholders             # rebuild them (--all for every one)
```

**Camera metadata** (GPS, device, capture time) stays in the uploaded original only:
`MetadataFreeFilesystem` is bound over `Spatie\MediaLibrary\MediaCollections\Filesystem`
(unless the app bound its own) and strips every conversion and srcset candidate before
it is written. Derivatives generated before the package shipped this still carry it:

```bash
php artisan cms:media:strip-metadata --dry-run   # list them
php artisan cms:media:strip-metadata             # strip them in place, then fix the placeholders
```

An app-level `<x-site.media-item>` override receives the placeholder as a `placeholder`
prop and `width`/`height` as attributes from the media block; put them on the `<img>`
(`MediaUrlResolver::placeholderStyle($placeholder)` builds the inline style).

**Rich editor uploads** go into the library as well, via
`MediaLibraryAttachmentPlugin` (registered in `configureRichEditor()` whenever the
library is enabled). Nothing to wire in an app. Two consequences worth knowing:

- an image pasted into a paragraph is a Mediathek item like any other — same tenant,
  same `Seiten` folder, same alt text, and it shows up in every media tool;
- older content keeps rendering. A `data-id` holding a path (Filament's default
  provider, or a WordPress import) still resolves, because `MediaUrlResolver` handles
  ids and paths alike.

The toolbar carries **one** upload route, `mediaLibrary`, not the built-in
`attachFiles`. The picker's modal uploads too (`SelectFileAction` builds its topbar with
`uploadAction(true)`) and does it better — with a folder, alt text and a conversion — so
a second button would only be a poorer way in. Drag-and-drop and paste stay live
regardless: Filament normally derives `hasFileAttachments()` from that button being
present, and `configureRichEditor()` sets the flag directly with `->fileAttachments()`
instead. A field may therefore declare its own `toolbarButtons()` without losing them.

A field opts out with `RichEditor::make('content')->plugins([])`, but note that drops
the CMS's other editor plugins with it.

**Panel options** — override `BasePanelProvider::mediaLibraryPlugin()` to change
navigation/slug/accepted types or swap the library page; the driver stays the single
owner of behavior.

**Picker UX (optional):** install
[`mmoollllee/filament-media-library-extensions`](https://github.com/mmoollllee/filament-media-library-extensions)
for the upload button, inline/dropzone uploads, auto-selection of fresh uploads and the
extended preview action (arrow-key navigation, PDF iframe, policy-aware URLs). Its
service provider wires the picker via `configureUsing()` on its own; the CMS only
switches the default driver to the trait-carrying subclass
(`CmsMediaLibraryDriverWithExtensions`) so modal tiles / the file-info sidebar get the
extended preview and fresh uploads auto-select. Feature toggles publish via
`--tag=filament-media-library-extensions-config`; an app registering its OWN driver via
`Cms::useMediaDriver()` opts in by using the
`Mmoollllee\FilamentMediaLibraryExtensions\Drivers\Concerns\HasMediaLibraryExtensions`
trait itself. Run `php artisan filament:assets` after every update of the extensions
package — its JS/CSS asset URLs are content-hashed.

**Fields** — use the dual-mode factory in your own blocks/resources instead of raw
components, and chain only methods that exist on BOTH `MediaPicker` and `FileUpload`:

```php
MediaField::image('image_path', legacyDirectory: static::uploadDirectory($tenant))
MediaField::media('media_path', ...)                      // images + videos
MediaField::document('file_path')                         // PDF/ZIP/Office → „Dokumente"
    ->label('…')->helperText('…')->acceptedFileTypes([...])
```

Values are media item ids (or legacy paths — same keys, both render). Resolve them via
`AssetUrlResolver::resolve($ref, ?conversion)` / `MediaUrlResolver` (`srcset()`, `alt()`,
`isVideo()`, `preload()`) or the `<x-site.image :media="$ref" :sizes="…">` component.
Keep refs inside the `blocks`/`payload` JSON — the draft stash overlays via `fill()`,
relations would bypass it, and the usage list reads only `blocks`, `payload` and `meta`.
Name the key like a media field, or register it (see "Where files are used"), so the
usage list and the delete protection see it.

**Authorization** — `MediaItemPolicy`/`MediaFolderPolicy` (tenant members manage the
current tenant, superadmin bypass via `before()`) are registered on the plugin models in
`CmsServiceProvider`; re-register with `Gate::policy()` to replace them. Item/folder
visibility itself comes from the driver's tenant scope (auto-active whenever a Filament
tenant exists).

**Legacy migration** — `cms:media:import` did this and has been removed now that every
install reports zero references. A picker still cannot hydrate a raw path and would drop
it on save, so an install arriving late with raw paths needs that command back: it was
last present in v0.17.6.

## 13. Tests against a core checkout

A change here often belongs with one in
[`mmoollllee/filament-cms-core`](https://github.com/mmoollllee/filament-cms-core), and until
that one is released, the tests here fail with the installed core. So they run against a
checkout of it, here next to this one, and in a copy, which leaves `vendor/` as Composer
installed it:

```bash
copy=$(mktemp -d)
rsync -a --exclude=.git --exclude=auth.json ./ "$copy"

# From here on again for every new state of the core:
core="$copy/vendor/mmoollllee/filament-cms-core"
rm -rf "$core" && mkdir "$core"
git -C ../filament-cms-core archive HEAD | tar -x -C "$core"
find "$copy/vendor/orchestra/testbench-core/laravel/storage/framework/views" -name '*.php' -delete
(cd "$copy" && vendor/bin/pest)
```

`git archive` packs what Composer would install, as of the last commit. For changes not
committed yet, copy the checkout in its place:
`rsync -a --exclude=.git --exclude=auth.json --exclude=/vendor ../filament-cms-core/ "$core"`.
The compiled views have to go since the files come with their old dates, and Blade would go
on using what it compiled from the core before.
