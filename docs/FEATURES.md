# filament-cms — Feature Reference

Every feature the engine ships, in brief, with an example. For wiring a new app see the
[README](../README.md); for extension points see [CUSTOMIZATION.md](CUSTOMIZATION.md).
The [workbench demo](../workbench) exercises everything below — run `composer serve` and
browse it.

**Contents:**
[Multi-tenancy](#multi-tenancy) ·
[Content engine](#content-engine) ·
[Block builder](#block-builder) ·
[Layout presets](#layout-presets) ·
[Fragments](#fragments) ·
[RichEditor](#richeditor) ·
[Shortcodes](#shortcodes) ·
[Menus](#menus) ·
[SEO](#seo-sitemap-robots) ·
[Redirects & 404](#redirects--404-management) ·
[Media & video](#media--video-conversion) ·
[Admin panel](#admin-panel) ·
[Field kits](#field-kits) ·
[Frontend](#frontend-views--components) ·
[Spam protection](#spam-protection) ·
[Commands](#console-commands) ·
[Bundled packages](#bundled-packages)

---

## Multi-tenancy

**Tenant-by-host resolution** — `ResolveTenantFromHost` middleware matches the request
host against `tenants.primary_domain` and stores the match in `CurrentTenant`
(`app(CurrentTenant::class)->get()`), which the whole engine reads. `CurrentTenant` is
bound `scoped()`: shared within a request or queued job, flushed between them, so Octane
and the queue worker never carry one request's tenant into the next. Hits are cached
forever (`tenant_domain:{host}`), misses never (a new domain works immediately).

**With and without `www.`** — a site answers to both spellings of its domain. The one that
is not its `primary_domain` redirects to the one that is (301, to the same page, in the
panel as well), so search engines and cookies know a single address. DNS and the
certificate have to cover both. Where the web server prefers a spelling itself (Plesk's
"preferred domain"), it has to be the same one or none: the opposite sends visitors round
in circles.

`cms:install` scopes it to the frontend route group; the apps append it to the whole `web`
group in `bootstrap/app.php` instead, so every web request knows its site:

```php
->withMiddleware(function (Middleware $middleware): void {
    $middleware->web(append: [
        ResolveTenantFromHost::class,
        ResolveActiveRedirects::class,
        EnsureTenantIsVisible::class,
    ]);
})
```

The package's own routes (the `/_resolve404` endpoint) name the tenant middleware
themselves and work with either wiring — Laravel runs a middleware listed twice once.

**Tenant visibility** — `TenantVisibility` (Public / Members / Archived) gates the whole
frontend via `EnsureTenantIsVisible`; members-only tenants require a logged-in tenant user.
A site can therefore be finished with the customer — on its live domain, closed to guests —
and go public by flipping one field: the "Sichtbarkeit" select on the tenant settings page
(Marke tab), for admins of the site and superadmins. It asks `TenantPolicy::changeVisibility()`,
so an app widens or narrows it with its own `Gate::policy()`; for anyone else the field is
absent and the allow-list of the page drops a crafted value. A guest of a closed site gets a 403.

**Moving a tenant to another domain** — the tenant settings page carries the
`primary_domain` field, superadmins only: host resolution answers with the first tenant
matching the request host, so this is the field that decides *which site serves a domain*,
a strictly bigger power than editing one's own site (`canManageDomain()` to widen or
narrow). A pasted address-bar value is reduced to the bare host, the forever-cached lookup
lets go of the old domain, and the panel — itself domain-scoped — redirects to the new one
instead of stranding the editor on a URL that no longer resolves. Installs with
`mmoollllee/filami` re-point the tenant's Umami website in the same save
(`syncOn: ['name', 'primary_domain']`).

**Branding inheritance** — a tenant with empty `brand_name`, `brand_claim`,
`primary_color`, SEO defaults, contact fields or social links inherits them from the
*branding tenant* (`cms.default_branding_tenant_id`, default: lowest id). One brand
tenant can therefore drive any number of satellite domains; the demo's second tenant
(`localhost`) proves it with zero own branding.

**Design tokens** — `Support\Branding\SiteTokens` turns the tenant's `primary_color` into
the site palette (`--color-primary`, `--color-surface`, `--color-muted-text`,
`--color-on-light`, two gradients) and writes it in both places that render the site:
onto the frontend `<body>` and into the Filament panel's `<head>`. So a color change is
live without a rebuild, and RichEditor / builder previews show the tenant currently
selected in the panel rather than the value compiled into the app's stylesheet. The app's
own `@theme` block stays the build-time default. See the
[CSS & HTML standard](CUSTOMIZATION.md#css--html-standard-every-consumer-follows-this).

**Roles** — the `tenant_user` pivot carries a `TenantUserRole` (admin/editor). Both roles
manage content *and* the tenant settings page (branding, contact, SEO); user management,
the site's visibility and taking over somebody's editing lock are admin-only.
`users.is_superadmin` unlocks cross-tenant administration and
layout presets. Policies: `ContentPolicy`, `TenantPolicy`, `UserPolicy` (auto-registered) —
override `TenantPolicy::update()` via your own `Gate::policy()` to restrict the settings
page to admins again. A role taken out of the enum leaves its value behind in memberships and
open invitations: such a member has no role ("—" in the users list), works on content like
every member, and gets a new one there.

**Model traits** — everything the engine expects from your models ships as traits
(`php artisan cms:install` scaffolds models that use them):

```php
class Content extends Model implements \Mmoollllee\Cms\Contracts\Content
{
    use AssignsCurrentTenant;    // creating(): tenant_id ??= CurrentTenant
    use ConvertsUploadedVideos;  // saved(): dispatch video re-encode for media blocks
    use GeneratesPathAndSlug;    // saving(): path/slug from title + blueprint
    use HasPublishingStatus;     // status()/isPublished()/scopeVisibleTo()/scopeOfType()
    use ResolvesLayoutPresets;   // resolvedLayoutPreset() → CSS classes
}

class Tenant extends Model implements \Mmoollllee\Cms\Contracts\SiteTenant
{
    use HasContents;             // contents() + visibleContents() (override to filter)
    use HasSpamQuestions;        // tenant-configured spam-protection questions
    use HasTenantUsers;          // users()/creator(), hasUser(), isVisibleTo()
    use InheritsBranding;        // the resolved*() branding cascade + SEO defaults
}

class User extends Authenticatable implements /* Filament tenancy contracts + */ \Mmoollllee\Cms\Contracts\User
{
    use BelongsToTenants;        // tenants()/roles + host-aware canAccessPanel()/getDefaultTenant()
}
```

## Content engine

**Content types (blueprints)** — a `Blueprint` class per type declares key, labels,
template, URL prefix, builder support, parents, onepager participation:

```php
class Blueprint extends ConfiguredContentBlueprint
{
    protected string $key = 'marketing.service';
    protected string $label = 'Service';
    protected bool $isRoutable = false;          // slug-only, no URL
    protected ?string $defaultTemplate = 'content.service';
}
```

**Site extensions** — `app/Sites/<Name>/SiteExtension.php` groups blueprints + Filament
resources per tenant `site_key`; `default` always loads, the tenant's `site_key`
extension loads on top. `DiscoversSiteBlueprints`/`DiscoversSiteResources` autodiscover
`<Type>/Blueprint.php` and `<Type>/Resource.php`. The package ships the `default`
extension (`default.page`, `default.section`) — a new app has pages with zero site code.

**Non-routable types** — `$isRoutable = false` swaps the "Pfad" input for a tenant-unique
slug, keeps `path` null and hides the type from routing/sitemap. For embedded-but-
referenceable records (FAQ entries, team members, services listed by a listing block).

**Notices ("Hinweise", opt-in)** — `Cms::enableNotices(on: [...])` adds the package's
`default.notice` type (a title and a rich text with a publishing window, `$expiresByDesign`)
with its own "Hinweise" resource. `<x-cms::notices />` renders the live notices, the latest
window first (all of them in a member's preview, the previewed one on top) — on the
homepage in the package's fallback page template (an onepager's start section included),
wherever an app's own templates place it otherwise; the `on:` templates list them under
"Außerdem auf dieser Seite". The component emits the shared classes `notices`,
`notice`, `notice-title` and `richtext`, which the app styles; `Notices::shown($tenant, request()->user())`
serves an app's own markup.

**Page hierarchy** — pages nest under pages (`default.page` allows `default.page`
parents): the form offers an "Übergeordnete Seite" select (cycle-safe — a page can
never become its own descendant), the parent's edit page gets a "Seiten verwalten"
action, the table indents nested titles and offers grouping by parent, and the
breadcrumb trail derives from the chain (path segments as fallback for unlinked
content).

**Parent-driven paths** — for routable types WITHOUT a `urlPathPrefix`, the parent
defines the path prefix and the record only owns its last segment
(`/howto` + child → `/howto/custom-blocks`, previewed live in the form). Renaming
a parent **moves the whole subtree**; old URLs fall through to the redirect/404
pipeline, which logs and auto-resolves them. Types with a `urlPathPrefix` keep
their type-based paths — the prefix wins over the hierarchy.

**Tree rules, enforced on save** — whoever writes (the panel, an import, a restored
revision), the saving hook refuses a `parent_id` of another tenant, one below the
record itself, and one of a type the blueprint's `allowedParentTypes()` does not list.
A type that lists none — every `urlPathPrefix` type — may still be filed under any page
of its tenant for structure (a jobs listing, a category overview), unless its blueprint
allows no parent at all (`allowsParent()`): then every parent is refused. Every walk up the
tree (`ContentTree::ancestorsOf()`) stays inside the tenant and ends at a cycle that a
raw write may still leave behind.

**Path generation** — `GeneratesPathAndSlug` + `PathGenerator` derive collision-free
paths from title/prefix on save. The stored `path` is THE address: computed on write,
read as it is — routing, links, sitemap and breadcrumbs all read the column
(`resolvedPath()`), `generatedPath()` answers what a save would store. A save and the
subtree it moves are one transaction, for every writer. A row that drifts anyway (a
blueprint gains a `urlPathPrefix`, a tenant switches `site_key`, an import writes past
the model) stays at its stored address until `php artisan cms:paths:check --fix` moves
it — with a redirect, like an edit would.

**Publishing** — `publish_from` / `publish_until` + `ContentStatus`
(Draft/Scheduled/Published/Expired). The website shows published, public content only
(`scopeVisibleTo`), to superadmins and tenant members as well; they see everything else
while their [preview](#drafts--preview) is active. The content tables show the planned
window under the status badge ("01.10.2026 10:00 – 15.10.2026 18:00", "ab 01.10.2026
10:00") wherever one is planned. The dashboard's to-do list flags expired records unless
their blueprint declares the expiry as the plan (`$expiresByDesign`, e.g. site notices).
Every time is the app's time zone (`app.timezone`, `APP_TIMEZONE` in the apps), stored as
entered.

**Visibility** — `ContentVisibility` per record. The form no longer offers `Members` ("Nur
Eingeloggt"); a record that still carries it stays hidden from everyone outside the
preview, logged-in members included.

**Template resolution** — `TemplateResolver` picks the Blade view:
`content.template` (per-record override) → blueprint `defaultTemplate()` →
`content.page`; each first tried site-specific (`{site_key}.content.page`), then global.

**Resolver caching** — `ContentResolver::findByPath()` caches hits until the tenant's
next write (or the page's `publish_until`) and 404s for 60s; a miss costs one indexed
lookup on the stored path, never a scan. Every frontend cache of a tenant — pages,
sections, sitemap, suggestions, redirect map, menus — sits under one cache generation
(`TenantCache`), which each content/menu/redirect/tenant write moves on **after it
commits**: content edits are live instantly, unchanged pages never query, and a visitor
arriving mid-save cannot put the old version back.

**Onepager** — a site can compose its frontend as a single scrolling page of section
contents (`default.section`): every section has its own path, every path renders the
same shell (`OnepagerShellController`); `ContentFragmentController` lazy-loads sections
via `/_content` (Alpine `siteOnepager`, shipped in `resources/js/frontend/` — see
[CUSTOMIZATION.md §10](CUSTOMIZATION.md#10-frontend-views--js)), with anchor deep-links,
scroll-synced URL/menu state and per-section teasers (`payload.has_teaser` + teaser
blocks). Sections are min-100vh with vertically centered content. The shell exposes
viewport-state extension hooks (`updateViewportState()`, `showLogo()`, `onResize()`)
so consuming apps can layer visual behavior — e.g. scroll-hint pills — on top
via override factories without forking the engine. The demo's second tenant
(localhost) is a live mini-onepager. The Seite/Sektion choice on the content form
is a BLUEPRINT flag (`$offeredInTypeSelect`): `default.section` ships with it off, and an
onepager site enables it by overriding that blueprint per site — so a pages-only brand
and an onepager brand share one installation without config switches; only routable,
offered types appear, rendered beside the title input.

**Navigation context** — `NavigationContextBuilder` gives every page breadcrumbs
(ancestor trail in one query), block anchors and sibling/child navigation for the
header partials; `backButton()` on the blueprint drives the "back to parent" pill.
The fallback header renders the trail with plain CSS truncation; richer behavior
(measured space fitting, logo-hover evade) lives in app view/JS copies
([CUSTOMIZATION.md §10](CUSTOMIZATION.md#10-frontend-views--js)).

## Drafts & preview

**Draft workflow** — the content + fragment edit pages replace the single save with a
pair, rendered in the form footer AND the page header: **"Entwurf speichern"** stashes
the validated form state into the record's `draft` JSON column (the live site keeps
serving the applied version), **"Änderungen anwenden"** is the classic save — it applies
the form state and clears the stash. The draft button is disabled while the form has no
unsaved changes (client-side hash comparison against the last fill/stash/apply baseline
— same formula as Filament's unsaved-changes alert, but independent of that panel
option). Reopening the form continues on the draft (the
virtual `status` derives from the DRAFT publishing window), the subheading + a warning
badge in the list tables flag pending drafts, and **"Entwurf verwerfen"** (header, only
while a draft exists) drops the stash after confirmation. The delete action moved from
the header into the form footer as an icon-only trash button. Draft-only saves do NOT
invalidate the warm frontend caches.

**Creating as draft** — the create pages offer **"Als Entwurf anlegen"** beside
"Erstellen" (footer + header): the normal create pipeline runs, but the applied row is
neutralized — content pages persist with an EMPTY publishing window (unpublished, the
entered window only takes effect on apply), the fragment page without active blocks
(`hasContent()` false → renders nowhere, the branding cascade keeps serving its
fallback) — and the full form state lands in the draft stash. The redirect target (the
edit page) therefore opens directly in the draft workflow.

**Preview mode ("Vorschau")** — the header's eye action first stashes the CURRENT form
state as the draft (same validation as "Entwurf speichern"; on failure the tab closes
and the form shows the errors), then opens the record's frontend URL with `?preview=1`
in a new tab — the preview always shows exactly what the form shows. Fragments/
non-routable types open the homepage/parent — they preview wherever they are embedded.
A record without a page of its own is named in that URL (`?preview_focus=ID`), and
`previewFocusFirst()` lets it win a slot that shows one entry of several ("the newest
offer") — lists show every entry in a preview anyway. Request-scoped, never for guests.
The sticky session flag is scoped PER TENANT (shared-cookie multi-site installs don't
leak the mode across sites), never activates on panel or Livewire request paths (an
overlay there would corrupt admin write flows), and every guest-facing cache builder
(sitemap, sections, redirect map, menu links, 404 candidates) bypasses the overlay —
draft data cannot be frozen into caches guests read. Draft persistence itself is
column-targeted: stash/discard write only the `draft` column, so they can never carry
other attribute changes into the live row. The mode is session-sticky (leave via `?preview=0` or the
floating badge's "Beenden"), and only superadmins/members of the resolved tenant can
activate it. While active, EVERY retrieved Content/Fragment overlays its draft
(`HasDraft` hooks the `retrieved` event) — pending changes show up on the record's own
page, in listing blocks, fragments and onepager sections alike, with zero call-site
changes. Guests always get the applied version; preview requests bypass the path cache
(logged-in resolution always does) so drafts can never leak into cached responses.

**App wiring** — the concrete models opt in:

```php
class Content extends Model implements \Mmoollllee\Cms\Contracts\Content
{
    use \Mmoollllee\Cms\Concerns\HasDraft;   // + Fragment model alike
}
```

Existing installs add the `draft` column by copying the
`add_draft_column_to_contents_and_fragments` reconcile migration (fresh installs get it
via the create migrations). App-owned frontend shells include the floating indicator
once per layout: `@include('cms::partials.preview-badge')` (inline-styled, no Tailwind
build dependency). Models without the trait keep the classic save-only pages — every
draft UI element hides.

## Versioning & restore

**Snapshot history** — models adopting `HasVersions` (Content + Fragment, opt-in like
HasDraft) record a full snapshot version for every APPLIED change: create, "Änderungen
anwenden" and restores. Built on `overtrue/laravel-versionable` +
`mansoor/filament-versionable`; the acting panel user is stored per version. The
**draft workflow stays invisible to the history**: stashing/discarding creates no
version (column-targeted persistence fires no model events) AND `draft` is excluded
from the snapshot whitelist — the whitelist derives from `$fillable` minus
`draft`/`sort`/tenancy/authorship bookkeeping, so table reordering never spams the
timeline and app-added columns version automatically.

**Revisions UI** — the edit pages' header gains a "Revisionen" action (badge = number
of revisions, hidden until history exists) linking to a per-resource revisions page
with side-by-side diff, version browser and restore. The shared base is
`ContentRevisionsPage`; the catch-all and fragments ship theirs, a site resource adds
a 3-liner + one `getPages()` route (see the workbench Service resource). **Restore
discards a pending draft** (announced via notification) — the stash would otherwise
re-overlay the just-restored state — and the restore itself records a new version.
A restored revision that shows files deleted since gets a warning: revisions do not
keep files from being deleted, so the page stays empty in their place.
The diff styles ship precompiled (`versionable.css` FilamentAsset), so panels without
a custom vite theme render them too.

**Dashboard: Letzte Änderungen** — `RecentVersionsWidget` lists the tenant's most
recent applied changes across contents AND fragments (author, relative time, blueprint
type label) with deep links to the managing resource's edit + revisions pages
(type-specific site resources win over the catch-all via ContentResourceLocator).
Strictly tenant-scoped; drafts appear only after applying.

**App wiring** — `use HasVersions;` on Content + Fragment, copy the
`create_versions_table` migration (or publish it from overtrue — identical shape),
done. `versionable.user_model` is pointed at `Cms::userModel()` automatically. Models
without the trait hide every versioning element, including the widget — safe to
upgrade before adopting. Retention defaults to 50 versions per record
(`CMS_VERSIONS_KEEP`, 0 = unlimited); pruned versions are force-deleted so the cap
actually frees storage, and hard-deleting a record removes its history. Deep links in
the widget honor resource `canAccess()`.

## Editorial locking

**One editor per record** — opening an edit page claims the record for that user; anyone
else opening it gets a blocking modal ("wird gerade bearbeitet", with the holder's name)
and can only go back or — with the right role — take it over. Built on
`blendbyte/filament-resource-lock`: the engine uses its model layer, modal, presence
observer and lock manager, but drives them from its own page concern
(`LocksRecords`), because the vendor's page trait collides with the draft workflow's
form footer and assumes every model carries the lock trait.

**Which records** — everything with an edit page: contents, fragments, redirects, layout
presets and menus. On menus the lock is held on the menu itself while its items are
written by the builder's own panels — the modal covers the page before a second editor
reaches them.

**Presence heartbeat** — the panel polls every 30s, and locks time out after 180s
(`CMS_LOCK_TIMEOUT`, bridged into the vendor config — the lock model reads it from there,
not from the plugin). That pairing is deliberate: without polling a lock is never
refreshed after page load, so a long edit would silently expire. Livewire throttles the
poll on its own while the tab is backgrounded, so a forgotten tab ages out instead of
holding a record hostage; `pollingVisible()` is deliberately NOT used, because it keys on
the polling element being in the *viewport* and the observer sits at the top of the page —
scrolling into the builder would stop the heartbeat mid-edit. Closing the tab releases
the lock immediately when the browser still manages to fire the request; the timeout is
the real safety net.

**Writes are guarded, not just the UI** — a client that dismisses the modal still cannot
write: both "Änderungen anwenden" (`save()`) and "Entwurf speichern" refuse with a
notification and re-raise the modal. Guarding the draft path matters because `draft` is
a **single slot per record** — two editors share it, so an unguarded stash would
overwrite the holder's work without leaving a version behind.

**Take-over** — the modal's "übernehmen" button is gated by `cms.take-over-lock`
(tenant admins + superadmins), checked server-side too, since the event can be
dispatched by hand. The lock manager is genuinely cross-tenant (`resource_locks` has no
tenant column), so it is hidden from the navigation and gated by `cms.manage-locks`
(superadmins only) — and it opts out of tenancy **per class**, by redeclaring
`$isScopedToTenant`, never via `Resource::scopeToTenant(false)`: that static lives on the
`Resource` base class, so calling the setter on a subclass switches tenant scoping off for
every resource in the panel. The vendor's audit-log resource is not registered at all
(ungated by default, and its table is not part of the engine's schema).

**App wiring** — `use HasLocks;` on Content + Fragment (the `cms:install` stubs already
carry it), copy the `create_resource_locks_table` migration, done. Models without the
trait keep the unlocked flow, so upgrading before adopting is safe. Expired rows are
cleaned up lazily on the next visit and hourly by
`filament-resource-lock:clear-expired` — that one needs a running scheduler.

**The same user in two tabs** — a lock is held per USER, so a second tab of the same
person refreshes it instead of being blocked. That case (and any write from outside the
panel — imports, console commands, a shared account elsewhere) is covered by a second,
independent guard: `GuardsRecordWrites` fingerprints the record when the form is filled
and compares it against the stored row before every write. On drift the write is refused
with *"Der Inhalt wurde zwischenzeitlich anderswo bearbeitet. Bitte die Seite neu laden,
um keine Änderungen zu überschreiben."*

The fingerprint hashes the raw stored attributes, not `updated_at`: second precision
would let two writes inside one second compare equal, and bookkeeping-only writes would
compare unequal — reordering the content tree touches `sort` on rows an editor may have
open elsewhere, and blocking their save over a drag is noise, not safety. `sort`, the
timestamps and the tenancy/authorship columns are therefore excluded (override
`fingerprintIgnoredAttributes()` for app-specific machine-written columns); the `draft`
stash is deliberately **included**, since it is one shared slot per record. The guard
needs no lock package and no trait on the model — pages carrying `ManagesDrafts` or
`LocksRecords` have it automatically. The tenant settings page has it without a lock:
two people can open the settings side by side, but whoever saves second is told to reload
instead of putting the old values back. Its fingerprint covers the columns the page
writes (`tenantFields()`), so a change elsewhere in the row does not hold up a save. The
Umami website id is left out: a queued job stores it, often right after a save, and the open
form takes it over unless somebody has typed another.

## Block builder

The customer-facing page composer, built on Filament's Builder field with a shared
factory so every builder (page, teaser, fragment, section children) behaves identically:

```php
BlockBuilder::make('blocks', $tenant, $blocks);                          // preview cards
BlockBuilder::make('blocks', $tenant, $blocks, previews: false);         // open forms
BlockBuilder::make('blocks', $tenant, $blocks, sortableGroup: 'section-blocks');
```

**Core blocks** — `section` (container: child blocks plus an optional header — title in
the row, eyebrow + intro text on demand), `text` (rich text with HTML source tab), `media`
(image/video upload with alt text, poster frame — else the still extracted from the video —
quality preset; the first media of a server-rendered page loads `eager` with
`fetchpriority="high"`, every later one and every `/_content` fragment stays lazy), `listing` (renders all
visible records of a content type as cards, e.g. services), `note` (editor-only). Views
ship in the package (`blocks::…` previews, `<x-block::…>` frontend) and are
`vendor:publish`-overridable.

**Section header on demand** — most sections never carry an eyebrow or intro text, so
the section form shows a faded, centered "Kopfbereich hinzufügen" link instead of an
empty editor; the fields appear on click, and on their own once they hold content. The
header layout lives in the block options. Only a truly blank value counts as empty
(`RichText::isBlank()`: an image-only intro is content), because a hidden field is not
saved.

**Fragment block (opt-in)** — `FragmentBlock` embeds a fragment by slug (resolved through
the branding cascade). Editors pick it from a list of the tenant's own and inherited
fragments; the row title names it, the preview says whether the page will show anything
and links to the fragment's edit page (or to the fragment list while the slug matches
nothing). Register it next to the core blocks; it needs a fragment model.

**Block registration** — the package binds the `BuilderBlockRegistry` from
`Cms::blocks()` (defaults to the core blocks). Add project blocks via
`Cms::registerBlocks([...Cms::defaultBlocks(), FragmentBlock::class, MyBlock::class])`
in a service provider — see the demo's "Custom blocks" HowTo.

**Inline preview editing** — with previews on, a block renders as a live preview card;
clicking it swaps to the edit form in place, "Fertig" returns to the preview. No modals.
A block whose form fails validation opens by itself. With `Cms::enableLazyBlockForms()`
the form behind a preview loads only once it is edited — far less markup and fewer rich
editors to start on long pages.

**Picker groups** — a block class may name a heading for the block picker
(`BaseBuilderBlock::group()`, like a block's category in Gutenberg); the picker lists
ungrouped blocks first, then each group under its heading, the clipboard entry below.

**Copy & paste blocks** — every block row has a "Block kopieren" action (copies
type + data as JSON to the clipboard, localStorage fallback for 24 hours); every block
picker offers "Aus Zwischenablage" — at the end, or between two blocks after the one
above — including *across pages, tenants and browser tabs*. From the keyboard: a click on
a block, outside its fields, selects it (framed); ⌘C copies it, ⌘V pastes after it (Ctrl
elsewhere). In a field or with text selected the keys copy and paste text as ever. A
builder only takes a block it offers, and only what fits the block's fields; any other
block is refused with a notice. Where the page already shows a builder that has the
block, the notice names it and says where it goes — a section's text pasted among the
sections: "„Text“ kann hier nicht eingefügt werden. Innerhalb von „Sektion“ einfügen.", a
section pasted into a section: "Außerhalb von „Sektion“ einfügen." On a page without a
section yet, a section's text gets only "Dieser Block kann hier nicht eingefügt werden".
(`BaseBuilderBlock::copyBlockAction()` / `pasteBlockAction()`, from
`mmoollllee/filament-builder-extensions`.)

**Cross-builder drag & drop** — blocks can be dragged between sections, into an empty one
too (all section child-builders share the `section-blocks` transfer group); the server
checks both builders against the form and keeps the order of both lists
(`->transferGroup()` of `mmoollllee/filament-builder-extensions`).

**Deactivate instead of delete** — the per-block gear ("Block-Optionen") has an "Aktiv"
toggle; inactive blocks stay in the builder dimmed, with an "inaktiv → aktivieren" pill
in the row header, and simply don't render on the site.

**Block options** — the gear action also carries the layout preset (scope-aware:
sections get `section` presets plus the header layout and a background-image upload,
other blocks get `section-child` presets), the heading level (h1–h3/none) and an anchor
id for #-links — ordered by use, the rarely set anchor and background image last.
Once an app registers icons (`Cms::registerBlockIcons(['leaf' => 'Blatt'])`, names from its
`icon` blade-icons set), every block but a section offers one there too — the icon of a
card or a list entry, which then also stands for the block in its builder row. The text block draws it ahead of eyebrow and title as
`<span class="block-icon" aria-hidden="true">` and marks itself `has-block-icon`; the app
styles both (`BlockIcon::html()` for app blocks that want the same).

**Option badges** — what the gear dialog holds shows in the block's row as small badges
(layout presets, `Kopf:` header layout, background image, `#anchor`), so an option that
lives in a dialog is never invisible.

**Previews that link to the source** — a block that stands in for content maintained
elsewhere links there from its preview: the listing to its type's list ("Services
verwalten"), the fragment block to its fragment. App blocks get the same two pieces:
`<x-cms::block-placeholder>` (the dashed stand-in card) and `<x-cms::manage-link>` fed by
`Filament\Support\ManagementLinks` (`forContentType()`, `forFragment()`,
`forFragmentSlug()`, `forFragmentList()` — each null unless the user may open the
target). Following such a link from a content or fragment form with unsaved changes asks
first — "Entwurf speichern" (a normal save where no draft workflow applies; on a create
page the held-back create), "Nicht speichern" or "Abbrechen" — instead of silently
dropping them (`ConfirmsLeaving`, used by `ManagesDrafts` and `CreatesDrafts`). The
question only follows targets inside the panel.

**Editable block titles** — `->title('title', placeholder: 'Titel', suffix: 'Sektion')`
(from the bundled `mmoollllee/filament-builder-extensions`) renders an inline text input in
the block's header row — name blocks without opening them.

**Per-site allowlists** — restrict what editors can add:

```php
'blocks' => [
    'root_allowlist'          => ['landing' => ['section', 'hero']], // default: ['section']
    'section_child_allowlist' => ['landing' => ['text', 'media']],   // default: all but section
],
```

## Layout presets

Named, reusable Tailwind class sets (`LayoutPreset` model + resource, superadmin-only)
that customers pick from a dropdown — layout freedom without a CSS editor. Scoped via
`LayoutPreset::SCOPES`: `content` (page width), `section` (grid), `section-child`
(column span), `section-header`, `listing-wrapper`. Superadmins can quick-create presets
from any preset dropdown.

**Shared on purpose:** presets are one pool for all sites of an installation. Without a
tenant a preset is offered on every site; a tenant only keeps it out of the other sites'
dropdowns. That is no boundary as it is for contents and media: resolving, previews and row
badges go by the id alone, so a preset works on whichever site refers to it. It holds a
title and class names, nothing one site has to keep from another.

```php
LayoutPreset::create([
    'scope' => ['section'], 'type' => 'Columns',
    'title' => 'Three columns', 'classes' => 'md:grid-cols-3',
]);
LayoutPreset::selectField('section', $tenant); // the grouped picker used everywhere
```

Resolution is N+1-free: controllers `preload()` the request's preset ids once,
blocks/views resolve class strings from the request-scoped `LayoutPresetResolver`.

## Fragments

Reusable block groups (CTA banners, contact boxes) managed once, embedded anywhere.
`FragmentResource` ships in the package; the model resolves with the branding cascade —
a satellite tenant without its own `cta` fragment automatically uses the branding
tenant's:

```blade
@foreach (fragment_model('cta')?->blocks ?? [] as $block)
    <x-dynamic-component :component="'block::'.$block['type']" :data="$block['data']" />
@endforeach
```

A template that shows a fragment in a fixed place (a note under the opening hours, a box
in the menu) renders it with `FragmentBlock::renderSlug()` — the same cascade, and null
while the fragment is missing, empty or renders nothing, so the heading that goes with it
can stay out too:

```blade
@if ($parking = FragmentBlock::renderSlug($tenant, 'parking'))
    <h3>Parken</h3>
    {!! $parking !!}
@endif
```

Editors place fragments with the opt-in `FragmentBlock` (see [Block builder](#block-builder)).
A fragment a TEMPLATE renders (a contact box under every product page, opening hours in
the footer) never appears in any builder — declare it, and the content form links to it
in an "Außerdem auf dieser Seite" box beside the builder:

```php
Cms::templateEmbeds('content.product', fragments: ['contact-box'], contentTypes: ['shop.offer']);
Cms::templateEmbeds('*', fragments: ['opening-hours']); // every page, e.g. the footer
```

Keys are the resolved view names (`TemplateResolver`); content types link to their
list, fragments to their edit page (or to the fragment list while missing). `*` skips
types without a page of their own.

A template that lists the record's own children declares them as `children`
(`Cms::templateEmbeds('content.section-downloads', children: ['acme.download'])`):
linked the same way, and for a type without a page of its own the parent select then
offers only the pages whose template lists it — preselected and out of the way when
there is one, required when there are several. A download filed under another section
would save, read as published and never appear. While no page uses such a template yet,
the record still saves — the listing page may come later — and the parent select says
it will not show until one does. Types with pages of their own keep a free parent: they
show at their URL wherever they live.

## RichEditor

The package standardizes Filament's RichEditor across all projects
(`BasePanelProvider::configureRichEditor()`, overridable per app):

**Toolbar** — bold/italic/…, headings, alignment, lists, blockquote/code, tables,
attachments, undo/redo, source code, custom blocks, embeds, merge tags
(via the bundled `awcodes/richer-editor` Source/Id/Embed plugins).

**Link picker** — a WordPress-style modal replacing the bare link tool: URL with
**internal-path autocomplete** (type "kon…" → pick `/kontakt`, powered by
`Mmoollllee\Cms\Filament\Forms\ContentPathSuggestions` querying your Content model)
and `wire:navigate` up front; tooltip title, CSS classes and `rel` live in a
collapsed "Erweitert" section (auto-expanded when the edited link carries such
attributes). Clearing the URL and saving removes the link. Applies via editor
commands (`setLink`/`unsetLink`).

Clicking into an existing link shows a floating **link bubble** (WordPress-style):
the href plus "Bearbeiten" (re-opens the picker modal, prefilled) and "Entfernen"
(unsets the mark client-side) — `tiptap-extensions/link-bubble.js`.

The autocomplete is reusable in any resource form — suggestions render as styled
two-line entries (title + path) and can auto-fill a sibling label field with the
page title:

```php
use Mmoollllee\Cms\Filament\Forms\ContentPathSuggestions;

ContentPathSuggestions::makeHrefInputWithLabel('payload.link', 'payload.link_label')
    ->label('Link'),
```

For a full link field group with the **same options as the picker modal** (URL,
button label, wire:navigate, collapsed Erweitert section with tooltip title /
CSS classes / rel) use the `LinkFields` kit, and render the stored values with
`PayloadLink`:

```php
use Mmoollllee\Cms\Fields\LinkFields;

...LinkFields::make('payload.link')
    ->fallbackLabel('Mehr erfahren')
    ->configure('url', fn ($field) => $field->helperText('Projektspezifisch'))
    ->toArray(),
```

`fallbackLabel()` names the text the template prints for a link without a label
(`labelOr()` below). The empty label shows it as its placeholder, and the right arrow key
takes it over. Without the call the label shows an example only.

```blade
@php $link = \Mmoollllee\Cms\Support\Content\PayloadLink::from($content->payload); @endphp
@if ($link->hasUrl())
    <a {{ $link->attributes(['class' => 'btn btn-sm']) }}>{{ $link->labelOr('Mehr erfahren') }}</a>
@endif
```

**Custom blocks** — block-level components inside rich text:
`ButtonGroupBlock` (CTA button rows — 7 variants, 3 sizes, icons, alignment) and
`NavigationCardGroupBlock` (mini teaser cards with label/description/arrow). Both render
through `<x-site.rich-editor.*>` views you can override per app. The button icons are
arrows and chevrons from the app's `icon` blade-icons set; an app offers its own icons
of that set with `Cms::registerButtonIcons(['phone' => 'Telefon'])` (name => label,
listed after the defaults). A button whose icon is not offered renders without one.

**HTML preservation** — `HtmlPreservePlugin` + the package's TipTap extensions keep
class-carrying `<div>`/`<span>` markup — and `<button>` elements — intact through TipTap's
HTML→JSON→HTML roundtrip; without it, TipTap strips unknown markup. This powers the blocks'
**HTML source tab** (`BaseBuilderBlock::richEditorWithSource()`): Editor and raw-HTML tabs,
two-way synced, switched by a small icon control in the editor's top-right corner. Buttons keep only `class` and `type` (default `button`), so editorial markup
like the consent banner's `<button type="button" class="consent-control--open">` survives
while inline handlers do not.

**TipTap extensions** — custom editor markup is always a pair: a PHP extension
(`Mmoollllee\Cms\Tiptap\*`, server-side rendering) and a JS extension
(`resources/js/tiptap-extensions/*.js`, editor-side), pre-built via esbuild
(`npm run build`) and published by `php artisan filament:assets`. The JS half
imports TipTap from `resources/js/tiptap-core.js`, which hands out the runtime
Filament already loaded (`window.FilamentRichEditor.tiptap.core`) — so each built
file stays under a kilobyte instead of carrying its own copy. Shipped:
`HtmlButton`/`HtmlDiv`/`HtmlSpan` (markup preservation), `link-attributes` (adds
title + wire:navigate to the link mark so the picker's fields survive re-editing),
`link-bubble` (the link picker's edit/unlink bubble) and `rich-text-surface`
(editor-only, no PHP half: puts `.richtext` on the ProseMirror element so the app's
content typography reaches the editing surface, not just the previews).
The demo's "TipTap extensions" HowTo walks through adding your own.

**Rendering** — `RichText::render($content)` renders stored rich text (TipTap JSON *or*
HTML) through the package `Renderer` (30+ TipTap PHP extensions), applies shortcodes and
spam-protects mailto/tel links. Use it in every view that outputs rich text.

## Shortcodes

WordPress-style `[tokens]` in any rich text, resolved against the current tenant:
`[company_name]`, `[contact_email]`, `[contact_phone]`, `[street]`, `[postal_code]`,
`[city]`, `[contact_address]`, `[logo]` — plus spam-protected `[contact_email_link]` /
`[contact_phone_link]` (the address as a link, obfuscated like any other contact link).
Editors insert them via the RichEditor's **merge-tag picker** (labels:
`Shortcodes::mergeTags()`, replaceable via `Shortcodes::useMergeTags()`).

```php
Shortcodes::extendDefaultsUsing(function (): void {
    Shortcodes::register('opening_hours', fn (array $attrs): string => '…');
    Shortcodes::registerMergeTagValue('opening_hours', fn () => '…');
});
```

Packages **add** a tag to whichever list the app runs with — `registerMergeTag()` is merged
on top of `useMergeTags()`, so an app curating its own labels does not have to know about
every installed package. `mmoollllee/filament-consent-control` uses it for the cookie-settings
button (`[consent_settings]`, picker label "Cookie-Einstellungen (Button)"), registering
itself when it is installed:

```php
Shortcodes::extendDefaultsUsing(function (): void {
    Shortcodes::registerMergeTag('consent_settings', 'Cookie-Einstellungen (Button)', fn () => new HtmlString('…'));
});
```

## Menus

`datlechin/filament-menu-builder`, tenant-scoped: drag-and-drop menus per tenant with a
"Inhalte" panel listing the tenant's pages, locations `header` + `footer` (extend via
`configurePanel()`), and a cached, link-ready lookup for views:

```php
Menu::linksForLocation('header', $tenant); // [['path' => '/features', 'label' => 'Features', …], …]
```

Each entry carries the item's own presentation metadata — `target`, `rel`, `classes`,
`icon` — alongside `path`/`href`/`label`, so a theme styles an entry from what the editor
set instead of inferring it. (Inferring is the trap: "the host differs, so it must be the
cross-site call to action" quietly claims every external link the site adds later.)

`icon` is a free-text field in the menu builder, so render it with `<x-site.menu-icon>`,
which drops an unresolvable name instead of throwing `SvgNotFound` on every page holding
the menu:

```blade
<a href="{{ $item['href'] }}" class="flyout-btn {{ $item['classes'] }}" target="{{ $item['target'] }}">
    <x-site.menu-icon :name="$item['icon']" class="size-4" />
    <span>{{ $item['label'] }}</span>
</a>
```

**Nested menus (opt-in).** Items an editor nests in the menu builder are dropped by
default, so every existing theme keeps its flat link list. `Cms::enableNestedMenus()`
adds `children` to each top-level entry — its direct child items in the same shape, one
level deep (deeper items are dropped). The fallback flyout renders them right below
their parent as `.flyout-btn.flyout-btn--child` (style hook, no default styling) and
marks a child active only on its own page (`currentNavigationPath()`), while the parent
stays active for its whole section. A desktop dropdown is app territory:

```blade
@foreach ($links as $item)
    <a href="{{ $item['href'] }}">{{ $item['label'] }}</a>
    @foreach ($item['children'] ?? [] as $child) … @endforeach
@endforeach
```

Cache invalidation covers menu, item and location changes — and content changes, so a
menu item linking a page follows it when the page is renamed (`ContentCacheObserver`).

## SEO, sitemap, robots

**SeoFields kit** — meta title (70), description (200), `noindex` toggle per record;
placeholders preview the computed defaults (tenant SEO settings + title composition).
All three are honoured by `<x-site.seo-head>` and the layout `<title>` out of the box.

**SeoHead seams** — projects extend the shared head without copying the view:
type-owned rules override `ContentBlueprint::noindex()` in the blueprint;
cross-cutting rules register `SeoHead::noindexWhen()`; extra JSON-LD via
`SeoHead::addSchema()` (hardened encoding). Resolution: editorial toggle →
blueprint → registry. See CUSTOMIZATION.md → "SEO head".

**Sitemap** — `SitemapController` serves `/sitemap.xml` per tenant: homepage, onepager
sections (as anchors), all routable published public content; cached per tenant.

**Robots** — `RobotsController` serves a `/robots.txt` pointing at the sitemap.

**Canonical trailing slash** — `CanonicalizeTrailingSlash` 301s `/pfad/` → `/pfad`
(preserves link equity from old WordPress URLs).

**Canonical letter case** — `ContentShowController` 301s `/Pfad` → `/pfad` when a page
answers under another letter case (MySQL's case-insensitive collation would otherwise
serve one page at two addresses, each with a self-referencing canonical).

## Redirects & 404 management

A redirection.me-style subsystem, zero-DB-cost on the happy path:

- **`ResolveActiveRedirects`** middleware serves manual/automatic redirects from a
  per-tenant forever-cache (warmed on every redirect edit) *before* content resolution.
- **404 logging** — unmatched paths land in `not_found_logs` (deferred + throttled,
  scanner probes filtered via `ignore_extensions` + `ignore_paths` wildcards — dotfiles,
  `.well-known`, script probes, WordPress/Joomla/Drupal internals — and requests that name
  themselves as referer on the same host), visible in the panel ("404-Log" resource,
  navigation badge = unresolved count) with a one-click "create redirect" action.
- **Fuzzy auto-resolve** — the branded 404 page calls `/_resolve404` asynchronously;
  `PathSuggestionResolver` scores the path against all visible content (slug match,
  similarity, token overlap). Score ≥ `auto_threshold` (0.92): the visitor is redirected
  and an *automatic* redirect (302) is persisted after `min_hits`; scores ≥
  `suggest_threshold` render as "Meinten Sie …?" links.
- **Redirect lifecycle** — `RedirectOrigin` Manual/Automatic/Suggested; an admin editing
  an automatic redirect promotes it to manual + 301 (`confirmed_status`). A redirect saved
  without a status answers with whatever `confirmed_status` says at the time. Deleting is
  soft — a trashed row blocks the resolver from re-creating the same automatic redirect.
- **Hit counting** (`hits`, `last_hit_at`, deferred) and **daily pruning** of stale
  low-traffic 404 logs and of rows the ignore rules match (`cms:prune-not-found-logs`,
  auto-scheduled).

Everything is tunable under `config('cms.redirects')` — thresholds, statuses, retention.

## Media & video conversion

**Media library (optional)** — with `ralphjsmit/laravel-filament-media-library`
installed (commercial; see the README for setup), every media input becomes a
WordPress-style picker against one **per-tenant Mediathek**: panel page („Mediathek",
group Inhalt), folders, search, filters, bulk actions, image editor, central
`alt_text`/`caption`. The wiring the package ships:

- `MediaField` (image/media/document) renders a `MediaPicker` — or the classic
  tenant-scoped `FileUpload` when the plugin is absent (`MediaLibrary::enabled()` gate,
  opt-out via `Cms::disableMediaLibrary()`). Same data keys in both modes.
- `CmsMediaLibraryDriver` owns behavior: tenancy auto-detected from the Filament tenant
  (items + folders stamped and scoped per tenant), disk from `Cms::useMediaDisk()`
  (default `public`), policy re-bridge, conversions (`responsive`, `800`, `400`, `thumb`
  + `og` 1200×630 for social embeds; none for SVG and ICO, which are always served as
  the original) — swappable via `Cms::useMediaDriver()`.
- **Conversion budget** (`cms.media`) — the frontend conversions render as **WebP**
  (`format`, default `webp`; `og` stays `jpg` via `og_format` because messenger
  link-preview crawlers still lag on WebP), and the `responsive` conversion is capped to
  **1920px** (`max_width`, `Fit::Max` — never upsized). The cap matters more than it
  looks: srcset candidates are generated *from* the responsive conversion's file, so an
  uncapped 4000px phone photo otherwise yields several multi-megabyte candidates no
  viewport ever requests. Both settings affect NEW conversions only — see
  `cms:media:prune` for the leftovers.
- **References are item ids in the same JSON keys** that used to hold paths;
  `MediaUrlResolver` (behind the stable `AssetUrlResolver` façade) renders both — ints
  via the Spatie Media API (URL-generator-aware, so private-disk installs work),
  strings as before. `<x-site.image>` emits `srcset`/`sizes`/`loading="lazy"` from the
  responsive conversions; block trees batch-preload refs (no N+1).
- **Blurred placeholders** — `<x-site.image>` and the media block give a library JPEG its
  intrinsic `width`/`height` (the box is reserved, nothing shifts) and lay the library's
  32px placeholder behind the `<img>` as a background until the file paints over it. The
  placeholder is no longer a `32w` srcset candidate, where the browser never picked it.
  `BlurredPlaceholderGenerator` replaces the stock generator and drops the source's
  metadata (a phone photo's EXIF preview turned ~1 KB into 40+ KB, inline in every page);
  `cms:media:placeholders` rebuilds the missing or metadata-laden ones (`--all`,
  `--dry-run`).
- **Metadata stays in the original** — `MetadataFreeFilesystem` (bound over the library's
  filesystem) drops EXIF/XMP/IPTC — GPS coordinates, device, capture time, embedded
  previews — from every conversion and srcset candidate on its way to the disk. Lossless
  (segments and chunks of JPEG/WebP/PNG, no re-encode), and the ICC profile stays so
  wide-gamut photos keep their colours. `cms:media:strip-metadata` cleans derivatives
  generated before (and runs the placeholder rebuild); originals are never touched.
- **Uploads up to 128 MB** — out of the box the library refuses anything over 10 MB
  and Livewire every temporary upload over 12 MB, so a phone video failed both. The CMS
  raises both to `cms.media.max_upload_size` (default 128 MB) and Livewire's signed
  upload window from 5 to 30 minutes, unless the app configured them itself to anything
  but the vendor default (`UploadLimits`; bytes or `256M`). PHP (`upload_max_filesize`, `post_max_size`) and the web server
  (nginx `client_max_body_size`) must allow the same on every server.
- **Where is this file used?** — the file info in the Mediathek lists every use under
  „Verwendet auf": page, fragment, website settings, menu or redirect, linked to its edit
  page, with its state (veröffentlicht / geplant / ausgeblendet / nicht veröffentlicht /
  nur im Entwurf). `MediaReferences` reads it from the stored content — blocks, page
  header, SEO, rich-text images, links by URL, draft stashes, tenant branding, menu items,
  redirects — never from an index of its own, so it cannot drift; the file info reads it
  through a cache every CMS write renews. A block switched off counts as a use, not as
  shown. A saved picker holds a bare id, so ids are only taken from keys named like a
  media field (`image_path`, `image_id`, `heroImage`, `gallery`, `galerie`, `titelbild`,
  `datenblatt`, …; never flags or counts like `max_files`); other names register via
  `Cms::registerMediaReferenceKeys()`, an app's own models via
  `Cms::registerMediaReferenceSources()` (contract `MediaReferenceSource`). `MediaField`
  refuses a picker key the Mediathek would not read (outside production it throws), and
  a picker saves no file that is gone: deleted after the form opened → validation error;
  an id left by a file deleted long ago drops out when the form loads.
- **Delete protection** — a file anything still uses cannot be deleted: not on its own,
  not with its folder, not in a bulk selection. The delete dialog shows the uses instead
  of a confirm button, the driver refuses before removing anything (a folder stays whole),
  and the item model refuses for code that deletes directly (`MediaItemInUse`;
  `MediaDeletionGuard::withoutProtection()` for deletes on purpose). Draft-only uses count:
  the draft would lose the picture on its next save.
- **Private media library** *(default; `cms.media.private`)* — nobody finds a library
  file by counting up ids: files are stored under `{id}-{token}/` with a random
  24-character token instead of `{id}/`, and keep that directory for good. A link
  becomes known once a page shows the file and stays valid after that — what was never
  shown stays hidden, what was shown is not taken back. Files uploaded before move once
  with `cms:media:secure` (by hand, `--dry-run` first — it lists every file with its old
  address, to check against the access log; `--keep` leaves files another site links
  to): all but those a published page shows right now, with the links stored as text in
  the CMS's tables (page text, buttons, menus, redirects, draft stashes, versions)
  rewritten to the new directory — only links to the moved file itself and its
  conversions, never to another file beside it.
  Static serving stays as it was (no PHP per image, CDN-friendly); what it does not do
  is access control — an editor can still share a link. Needs a disk without directory
  listing and Spatie's default path generator (an app with its own keeps it, and the
  feature stays off).
- **A link outlives the file it names** — replacing a file in the Mediathek (or its web
  version replacing an uploaded video) gives it a new directory, and the old file goes.
  Every address the item had before redirects (302) to its current file, a conversion to
  the same conversion: links in the text, in redirects and menus, bookmarks and search
  results. Such links still count as a use of the file.
- Default folders per tenant — flat, context-based: **Branding** (logos, favicon, OG),
  **Seiten** (block/hero media), **Dokumente** (downloads); provisioned lazily,
  renamable via `Cms::useMediaFolderNames()`.
- **Picker UX via `mmoollllee/filament-media-library-extensions`** *(optional, auto-wired
  when installed — the default driver switches to the trait-carrying subclass)*: upload
  button on the picker, inline/dropzone uploads with progress tiles, auto-selection of
  fresh uploads, and the extended preview action (arrow-key navigation, inline PDF
  preview, policy-aware URLs) on field/modal tiles and the file-info sidebar.
- **Editor uploads land in the Mediathek too.** `MediaLibraryAttachmentPlugin`
  carries a `FileAttachmentProvider` to both the RichEditor and the renderer, so an
  image pasted into a paragraph becomes a library item (tenant, folder `Seiten`,
  central alt text) instead of a loose file under `fileAttachmentsDirectory()`. The
  node's `data-id` holds the item id and `src` is regenerated from it. Filament reads
  the provider off the plugin on both ends — setting it on the field alone would store
  ids the frontend cannot resolve. Existing path-shaped ids keep rendering:
  `MediaUrlResolver` resolves ids and paths alike.
- **Legacy references** — raw file paths in blocks, payload, drafts and tenant
  branding, including images embedded in rich text, were converted to item ids by the
  one-time `cms:media:import`. It has been removed now that every install reports zero;
  v0.17.6 is the last release carrying it. `MediaUrlResolver` still resolves a stored
  path, so anything that was never migrated keeps rendering — but a file with no item
  is invisible to the Mediathek, to `cms:media:prune` and to any question about which
  media are still used, so deleting the directory it sits in looks safe from every
  angle the tooling can see.
- `cms:media:prune` reclaims disk the library never cleans up itself: conversions
  superseded by a format/size change (the library only knows the name it writes *today*,
  so a `jpg`→`webp` switch abandons the old file), srcset candidates dropped by a
  narrower `max_width`, the files, flags and srcset of conversions a file no longer
  gets (an SVG's, since SVGs get none), `{id}/` directories with no media row, and private
  `{id}-{token}/` directories a move to a new token left behind — checked against the
  row right before deleting, never one that holds the row's only copy after a move was
  cut short, and never a folder that merely looks like one (`2024-Betriebsanleitungen/`
  is reported, like a legacy tree). Expected file names
  come from the media rows themselves, so pending conversions survive a scan; a legacy
  `2020/01/…` upload tree is **reported, never deleted** — a year is indistinguishable
  from an id, so only an admin can confirm the import is settled. `--dry-run`, and a
  confirmation prompt unless `--force`.

**Video conversion** — the media block accepts images and videos, and videos are made
web-friendly once, on upload. Library uploads (picker, Mediathek, replace) go through
`LibraryVideos`: every container but MP4, WebM and Ogg — `.mov` above all, straight from
a phone it plays in Safari only, but also `.avi`, `.wmv`, `.mkv`, `.m4v` … — is converted
whatever it holds. An MP4 can hold HEVC or AV1 as well, so the worker asks `ffprobe` and
converts one whose video is not H.264, is wider than 1920 px, or is above
`cms.video.recompress_threshold` (10 MB) at a bitrate above `cms.video.max_bitrate`
(8000 kbit/s); a copy of a converted video passes as it is. Without `ffprobe` the size
decides alone. WebM/Ogg stay as uploaded. `ConvertLibraryVideo` (queued after the upload
commits, 10 min timeout, 2 tries) encodes H.264/AAC MP4, ≤1920px, `faststart`, CRF from
`cms.video.quality` (high 23 / medium 28 / low 33, default medium), and swaps the result
in through the item's single-file collection: the item id pages store stays, the
original and its stills go, the MP4 gets its own. The swap waits for a replacement the
editor is uploading and leaves it alone, also when the queue runs jobs inline. The file
info shows the state (wird vorbereitet / wird umgewandelt / umgewandelt / fehlgeschlagen
— a failed one is served as uploaded). Legacy path-based uploads keep the older pipeline: `ConvertsUploadedVideos`
(Content model trait) dispatches `ConvertVideoForWeb` with the editor-chosen preset and
optional audio strip, `video_status` on the block. Both use the same ffmpeg recipe
(`VideoTranscoder`). Requires an `ffmpeg` binary on the server (bundled
`pbmedia/laravel-ffmpeg`) and a queue worker whose `--timeout` and the connection's
`retry_after` exceed 600 s. The stills of a library video (`thumb`, `400`, `800`,
`responsive`) are always queued, even `thumb`, which the vendor renders inside the upload
request for images: ffmpeg then runs in the queue worker only, so a PHP-FPM pool locked
down with `open_basedir` needs no exception for it — the worker's CLI PHP must be able
to reach the binary.

## Admin panel

`BasePanelProvider` gives every project the same panel with one thin subclass:

- **Tenant switching** — Filament tenancy keyed by `primary_domain`, tenant menu with
  "Seiten-Einstellungen", per-tenant **branding in the panel itself** (brand name, logo,
  primary color as Filament palette). The settings sit in the sidebar as well, last in
  "Global", for whoever may open them; the groups keep their order.
- **Default resources** — catch-all "Seiten" (`Cms::contentResource()`), Fragments
  (when a fragment model is configured), Redirects, 404-Log, Layout-Presets (superadmin),
  Users, plus every site-extension resource. Override `panelResources()` only to add.
- **Content form** — title+slug/path input with live URL preview & visit link
  (`blendbyte/filament-title-with-slug`), tabbed layout (Inhalt / Teaser / Einstellungen),
  builder with sidebar (structure, template/layout, collapsed SEO "Meta"), opt-in
  "Titelbereich" page-header section, opt-in raw payload editor.
- **Defaults and inherited values** — the site settings, the redirects, "Website anlegen"
  and the role of a new member show what applies while a field is empty as its placeholder
  instead of filling it in. In a text field the right arrow key takes it over as the field's
  own value. Your own forms do the same with `fallbackPlaceholder()`
  ([CUSTOMIZATION.md §9](CUSTOMIZATION.md#defaults-and-inherited-values-in-forms)).
- **Duplicate** — every content row has "Duplizieren": modal prefilled with
  "… (Kopie)" + a fresh collision-free path/slug, copy starts as a draft, redirects
  straight into editing the copy.
- **Open** — every routable row links to its live URL in a new tab.
- **Back and forward in Safari** — a panel page Safari restores from its back/forward
  cache loads anew, as Chrome loads it. Safari keeps the pages there despite Livewire's
  `Cache-Control: no-store` and, restoring one, empties every `autocomplete="off"` input
  without a default value (the page title, a colour), while the form's state still holds
  the values.
- **Topbar "Öffnen"** — the button beside the global search targets the frontend page of
  the record currently open in the panel (its own URL, the parent page for non-routable
  types) and falls back to the site's homepage everywhere else. It resolves from the
  current route (`FrontendLinkResolver`), so any panel resource whose model implements
  `Contracts\HasFrontendUrl` — site extensions included — gets it without wiring.
- **Parent-scoped listings** — child-type resources accept `?parent=` (heading
  "Services: Websites", create keeps the parent) and edit pages get generated
  "… verwalten" header actions for child types (blueprint `allowedParentTypes()`).
- **Dashboard** — tenant + content overview widgets (counts, status breakdown, quick
  links). Login (dev prefill via the `CMS_DEV_LOGIN_*` env vars, local env only), profile page,
  tenant registration + tenant profile (branding/contact/SEO/spam questions) pages
  included.
- **Base pages** — site resources' pages extend `ContentListPage` / `ContentCreatePage` /
  `ContentEditPage` and inherit everything above (incl. payload-preserving saves) in 3
  lines per page.

## Field kits

Composable field sets (`FieldKit`) used across resources — compose, don't copy:

```php
SeoFields::make()->without('og_image')->toArray();
PublishingFields::make()->defaultVisibilityUsing(fn () => 'members')->toArray();
PageHeaderFields::make()->uploadDirectory("tenants/{$siteKey}/hero")->toArray();
MyKit::make()->prepend([$first])->extend([$extra])->only('title', 'subtitle');
```

Shipped: `SeoFields` (meta title/description/noindex), `PublishingFields` (status +
window + visibility), `PageHeaderFields` (`payload.hero.*`: size, title, subtitle,
thumbnail, image, CTA, float image) with the `RendersPageHeader` resource trait.

## Frontend views & components

Brand-agnostic fallbacks under the `cms::` namespace + root view locations — an app
overrides any of them by shipping the same path (`vendor:publish --tag=cms-frontend`):
`frontend/standalone` + `frontend/onepager` shells, `content/page`, branded `errors/404`
(with the async resolver + suggestions) and `errors/500`, header partials
(floating header, breadcrumbs, flyout), and the `<x-site.*>` design components
(`layout`, `content-blocks`, `section-header`, `listing-card`, `media-item`, `card`,
`button`, `footer`, rich-editor block views). Per-site error pages:
`{site_key}/errors/404.blade.php` wins over the shared one.

The Alpine components those views bind against (`siteOnepager`,
`siteChildNavigation`) ship as ES modules in `resources/js/frontend/` — architecture
only (lazy loading, history, navigation context, menu state). `siteHeadroom` joins them
as an opt-in for an app's own sticky header (hide on the way down, back on a small
scroll up). Apps bundle them via
their own Vite build, register them with `registerCmsFrontend(Alpine, overrides)` and
layer brand behavior (scroll hints, hero fades, header measuring, scroll stores) on
top through the override seam and the viewport-state hooks
([CUSTOMIZATION.md §10](CUSTOMIZATION.md#10-frontend-views--js)). Fallback UI strings
are translatable (`lang/de` + `lang/en`, publish tag `cms-lang`).

## E-mail layout

A shared, tenant-branded HTML e-mail layout so every mail the system sends carries the
same chrome — the tenant logo, primary color and contact footer — without each app
rebuilding it. Anonymous component under the `cms::` namespace:

```blade
{{-- resources/views/emails/whatever.blade.php --}}
<x-cms::mail :tenant="$tenant" heading="Neue Anfrage" preheader="Kurzvorschau im Postfach">
    <p>Freitext / Tabellen / was der Mailable braucht …</p>
</x-cms::mail>
```

The layout resolves branding through the standard cascade (`resolvedPrimaryColor()`,
`resolvedSiteSetting('company_name'|'street'|…)`), so it inherits from the branding tenant
like the frontend does. Props: `tenant` (falls back to the request-scoped `CurrentTenant`
when omitted — pass it explicitly for queued mail), `heading`, `preheader`, `title`
(defaults to heading → brand name), `footnote` (the small print above the copyright;
defaults to a German "automatisch versendet" note). Inline styles + a 600px table shell
keep it robust across mail clients; publish with `vendor:publish --tag=cms-views` to
override.

**Mail-safe logo** — the layout resolves the logo through `resolvedMailLogoUrl()`
(`Support\Mail\MailLogo`), not the raw frontend URL, because SVG doesn't render in Gmail
or any Outlook (only WebKit clients like Apple Mail show it) and data-URI embedding
doesn't rescue it. Resolution order: the tenant's **dedicated raster e-mail logo**
(`mail_logo_path`, a PNG/JPG uploaded on the profile "Marke" tab) → the main logo passed
through if it's already raster → the brand name as text. Both `mail_logo_path` and the
main-logo fallback follow the **branding cascade** (`resolveInheritedAssetPath`) — a
satellite tenant with no own value inherits the branding tenant's mail logo, exactly like
the frontend logo; an inherited dedicated mail logo takes precedence over the tenant's own
main-logo fallback. The profile field **previews the inherited default** (placeholder +
image) like the other brand assets, so admins see what an empty field will use. An SVG logo
is never linked, so when the site logo is an SVG, upload a PNG in the dedicated field to
show a logo in e-mail. Absolute URLs throughout (mail clients have no base URL).

## Spam protection

- **Obfuscated contact links** everywhere rich text renders (`SpamprotectHtml` swaps the
  address of a `mailto:`/`tel:` link for an encrypted token). The link keeps its
  class, other attributes and content, so a phone button stays a button, icon included.
  The frontend runtime opens them as soon as an app's bundle imports it
  (`installSpamprotect()` without it): listening on the document, it covers links in
  sections the onepager loads later, which `yannkuesthardt/laravel-spamprotect`'s own
  script — it binds the links present at DOMContentLoaded — never reaches. A link is
  decrypted when it is pointed at, focused or touched and gets its real `href`, so the
  click follows it natively; a click that comes first opens the address itself.
  Where the address would still show — as the link text, `0731 1234` on `tel:+497311234`
  included, or in an attribute such as a tooltip — it is written as numeric character
  references; `wire:navigate` is dropped, since it would turn the click into a jump to
  the page's own `#`.
- **Spam quiz for forms** — tenants manage question/answer pairs in their profile
  (`HasSpamQuestions` tenant trait, seeded defaults in `DefaultSpamQuestions`); Livewire
  forms `use WithSpamQuiz` to render + validate a random question
  (`AbstractTenantAwareForm` is the tenant-aware Livewire form base to build on — it
  also owns the operator mail's facts: the locked `$sourceUrl` via
  `captureSourceUrl()` in `mount()`, and `submittedAt()` in the app's time).

## Analytics events (optional, with `mmoollllee/filami`)

- **Phone/mail clicks** counted everywhere — plain `tel:`/`mailto:` anchors via the
  delegated listener in `<x-filami::events />`, obfuscated ones via the
  `data-filami-event` attribute `SpamprotectHtml` puts on them (name only: event data
  would write the address back into the markup; and not `data-umami-event`, whose
  click handler would race the one decrypting the address).
- **Outbound clicks** — any `http(s)` link to another host reports `outbound-click`
  with the target host. `UMAMI_INTERNAL_DOMAINS` declares further own domains as
  internal; leaving it unset counts a hop between them, which is usually what you
  want when the second domain is its own destination.
- **Form funnels** — a form on `AbstractTenantAwareForm` that returns a name from
  `$analyticsName` reports `<name>-start` on first interaction (render
  `{!! $this->analyticsAttributes() !!}` on the `<form>` tag) and `<name>-submit`
  from `trackConversion()`. Call the latter as the last line of `submit()`: bots,
  validation failures and mailer errors must not count as conversions.
- **Read back** on the panel's "Statistiken" page, in its events widget, which breaks an event down by the
  properties passed to `trackConversion()`. Those are stored next to the pageview —
  pass categories, never anything identifying the sender.

## Console commands

```bash
php artisan cms:install [--force]  # scaffold a fresh app: config (models pre-wired), migrations,
                                   # model + panel-provider stubs, frontend routes, filament:assets
php artisan cms:clear-tenant-cache [--tenant=ID] [--no-warm]  # flush + rewarm per-tenant caches
php artisan cms:paths:check [--tenant=ID] [--fix]  # report rows off their generated path; --fix moves them
php artisan cms:prune-not-found-logs [--days=90] [--min-hits=3]  # scheduled daily
php artisan cms:media:secure [--tenant=ID|site_key] [--keep=IDS] [--dry-run]  # move files uploaded before the private library, once
php artisan cms:media:prune [--dry-run] [--force]  # orphaned/superseded files on the media disk
```

`cms:paths:check` is read-only without `--fix` and fails only on rows that cannot move
(another record holds the corrected path), so it can gate a deploy. Run it with `--fix`
after a deploy that changes how a type is addressed (`urlPathPrefix`, routability) or after
a tenant's `site_key` changes: each drifted row is re-saved through the model, moves its
subtree along and leaves a redirect from the old address.

`cms:install` is idempotent: existing files are reported and skipped, so it is safe
on an already-integrated app (`--force` overwrites the scaffolding). The one manual
step it leaves: adding `Concerns\User\BelongsToTenants` + the contracts to your User
model (it never touches existing app code).

## Bundled packages

| Package | Used for |
|---|---|
| `mmoollllee/filament-builder-extensions` | inline editable block titles (`->title()`), drag & drop between builders, block copy & paste |
| `mmoollllee/filament-fallback-placeholder` | a default or inherited value as the placeholder of an empty field (`->fallbackPlaceholder()`), in a text field taken over with the right arrow key |
| `blendbyte/filament-title-with-slug` | title + slug/path input with URL preview |
| `datlechin/filament-menu-builder` | drag-and-drop menus (tenant-scoped by the package) |
| `defstudio/filament-searchable-input` | the internal-path autocomplete inputs |
| `blendbyte/filament-resource-lock` | the locks, blocking modal and presence heartbeat behind `HasLocks` |
| `mansoor/filament-versionable` | the revisions page (side-by-side diff, restore) |
| `overtrue/laravel-versionable` | the snapshot storage behind `HasVersions` |
| `awcodes/richer-editor` | RichEditor source-code / id / embed plugins |
| `ueberdosis/tiptap-php` | server-side rich-text rendering |
| `yannkuesthardt/laravel-spamprotect` | e-mail/phone obfuscation components |
| `pbmedia/laravel-ffmpeg` | the video re-encode job |
| `ralphjsmit/laravel-filament-media-library` | *(optional, commercial)* the per-tenant media library + picker |
| `spatie/laravel-medialibrary` | *(optional, with the plugin)* file storage/conversions backend |
| `mmoollllee/filament-media-library-extensions` | *(optional, with the plugin)* picker upload button, inline/dropzone uploads, extended preview |

`filament/filament` v5 and Laravel 12 are peer requirements of the consuming app.
