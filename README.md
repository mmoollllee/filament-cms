# mmoollllee/filament-cms

Shared CMS engine for multi-tenant marketing websites (Laravel 12 + Filament v5) — the
WordPress replacement for client projects. One updatable package carries the engine;
each site keeps its own models, content types, blocks, views and design.

- **Two packages:** the content engine (content types, block builder, RichEditor stack,
  drafts, versions, locking, media) lives in
  [`mmoollllee/filament-cms-core`](https://github.com/mmoollllee/filament-cms-core); this
  package is the site layer on top and requires it. Both share the namespace, so an app
  changes its repositories and one line (see *Upgrading to v0.26* below).
- **Namespace:** `Mmoollllee\Cms\`
- **What it ships:** domain-based multi-tenancy with branding inheritance, the content
  engine (types/blueprints, hierarchical paths, publishing windows, templates), a
  draft/preview workflow ("Entwurf speichern" + session-sticky Vorschau mode that
  overlays pending changes everywhere they render), snapshot versioning with
  side-by-side diffs, restore and a tenant-wide "Letzte Änderungen" dashboard widget
  (drafts stay out of the history), the customer-friendly block builder
  (previews with inline editing, copy/paste, drag & drop across sections, layout
  presets), the RichEditor stack (link picker with internal-path autocomplete, custom
  blocks, HTML preservation), redirects + 404 management with fuzzy auto-resolve,
  sitemap/robots, spam-protected contact output, video re-encoding, and the complete
  Filament admin panel.
- **Feature reference (all of it, with examples):** [`docs/FEATURES.md`](docs/FEATURES.md)
- **Extension points:** [`docs/CUSTOMIZATION.md`](docs/CUSTOMIZATION.md)
- **Self-documenting demo:** [`workbench/`](workbench) (see below)

## Installation

The package auto-discovers its `CmsServiceProvider` (engine singletons incl. the block
registry, views, policies, cache observers, the async 404-resolver route, scheduled
pruning). The app provides models, config, a thin PanelProvider and its frontend views.

### 1. Composer

Composer only reads `repositories` from the ROOT composer.json — the entries this
package declares for its own dependencies are ignored in consuming apps. Every
client app must therefore declare ALL of these repositories itself:

```jsonc
{
    "repositories": [
        // the package itself, and the content engine it builds on:
        { "type": "vcs", "url": "https://github.com/mmoollllee/filament-cms" },
        { "type": "vcs", "url": "https://github.com/mmoollllee/filament-cms-core" },

        // dependencies of filament-cms that are not on Packagist:
        // — Filament's plugin registry (license required for awcodes/richer-editor):
        { "type": "composer", "url": "https://packages.filamentphp.com/composer" },
        // — the builder tools (block titles, drag & drop between builders, copy & paste):
        { "type": "vcs", "url": "https://github.com/mmoollllee/filament-builder-extensions" },
        // — defaults and inherited values as placeholders:
        { "type": "vcs", "url": "https://github.com/mmoollllee/filament-fallback-placeholder" },
        // — memberships, invitations and the access list:
        { "type": "vcs", "url": "https://github.com/mmoollllee/filament-tenant-access" }
    ],
    "require": {
        "mmoollllee/filament-cms": "^0.26"
    }
}
```

`composer install` needs an `auth.json` with your filamentphp.com credentials
(for the plugin registry). Everything else resolves from Packagist.

**Upgrading an app that requires `mmoollllee/filament-builder-title` itself** (the CMS
bundled it before `filament-builder-extensions` replaced it): remove it from `require` and
its repository from `repositories`, add the `filament-builder-extensions` repository above,
then `composer update` (updating the CMS alone needs `-W`: it brings Filament 5.12 along)
and `php artisan filament:assets`. The two packages conflict — both define `->title()` —,
so Composer refuses the update while the old one is still required.

**Upgrading to v0.26** (the engine moved to `mmoollllee/filament-cms-core`): add its
repository above, then let the tenant model implement the site layer's full contract —
`implements \Mmoollllee\Cms\Contracts\SiteTenant` instead of `…\Contracts\Tenant`, which
is now the engine's minimal one (membership only). filament-tenant-access types its tables
on the owner contract SiteTenant brings along, so a model left on the old line fails there.

**Upgrading from v0.26.13 or older:** an empty field shows the default or the inherited
value that applies as its placeholder and is saved empty, with
`mmoollllee/filament-fallback-placeholder`: add its repository above. Composer does not ask
for it: without the entry `composer update` takes the newest release it can still resolve,
v0.26.13 at most, and reports nothing. It fails only where the app's constraint allows no
such release. In the same step as the update:

- Copy the `allow_empty_locale_and_redirect_status` migration into the app. The panel saves
  the language of a new site and the status of a redirect empty where nobody chooses one;
  without the migration that fails.
- Run `php artisan filament:assets`: it publishes the script behind the right arrow key.
- Fall back where the app reads such a value itself. An app with its own shell prints
  `<html lang="{{ $tenant->default_locale ?: app()->getLocale() }}">`. A view or other code
  that reads a button's `variant`, `size` or `icon_position`, a button group's `alignment`,
  the page header's `size` or a media block's `video_quality` does as the engine does
  (`$button['variant'] ?? 'primary'`), and the status of a redirect is
  `$redirect->resolvedStatusCode()`.
- Name the text a template prints for a link without a label in its `LinkFields` group,
  `->fallbackLabel('Mehr erfahren')`; until then the empty label shows an example only
  ([RichEditor](docs/FEATURES.md#richeditor)).

The app's own forms show defaults and inherited values with `fallbackPlaceholder()`
([Defaults and inherited values](docs/CUSTOMIZATION.md#defaults-and-inherited-values-in-forms)).
A release before this one cannot answer for a redirect without a status. Let none of its
processes serve requests once this one is live (a deploy reloads PHP for that). To go back
to an older release, roll the migration back first and clear the cache
(`php artisan cache:clear`) after the switch.

**Upgrading from v0.26.11 or older:** a public page whose form has expired asks in German
whether to load it anew once the app's `livewire-boot.js` imports `expired-page.js` of
filament-cms-core ([Livewire and Alpine](docs/CUSTOMIZATION.md#livewire-and-alpine)).

**Upgrading from v0.26.8 or older:** the frontend runtime opens the spam-protected contact
links itself, so an app that calls `registerCmsFrontend()` drops its import of
laravel-spamprotect's script, or its own copy of it, and rebuilds its assets
([frontend JS runtime](docs/CUSTOMIZATION.md#frontend-js-runtime)). Not before the update:
v0.26.8 opens none while `SPAMPROTECT_KEY` is empty, v0.26.7 opens them only once Alpine
has loaded, older versions leave them to that script.

**Upgrading from v0.26.7 or older:** a page with a Livewire component leaves Livewire to
the app's bundle now, as the onepager always did, and loads one Alpine instead of two. The
bundle has to start Livewire when `window.livewireScriptConfig` is set, and an app with its
own shell includes `cms::partials.livewire-script-config`
([Livewire and Alpine](docs/CUSTOMIZATION.md#livewire-and-alpine)).

**Upgrading from v0.26.6 or older:** the tenant settings page no longer offers a footer
text, and its column goes. In the same step as the update, copy the
`drop_footer_text_from_tenants_table` migration into the app and take `footer_text` out of
the tenant model's `$fillable` and out of the tenant factory, which otherwise inserts into
a column that is gone. The migration deletes the stored texts. The package never rendered
them; an app that shows them in its own footer moves them into a
[fragment](docs/FEATURES.md#fragments) first.

**Upgrading from v0.26.1 or older:** the tenant settings page saves the favicon now. A
tenant model scaffolded by `cms:install` up to v0.26.1 lacks `mail_logo_path` and
`favicon_path` in `$fillable` — add both, or the page keeps discarding the e-mail logo and
the favicon without an error.

**Upgrading from v0.23 or older:** the stored `path` is the address now. Routing, links,
the sitemap and breadcrumbs read the column instead of composing the path up the
ancestors, so a row whose stored path drifted from the composed one (a blueprint that
gained a `urlPathPrefix`, a changed `site_key`, an import written past the model) is
served at its stored address after the update, and the address links pointed to before
answers 404. Run `php artisan cms:paths:check` once after deploying the update: it lists
those rows, and `--fix` moves each to its generated path — the address links pointed to
before — with a redirect from the stored one
([console commands](docs/FEATURES.md#console-commands)).

### 2. `cms:install`

```bash
php artisan cms:install
php artisan migrate
```

One command scaffolds the whole integration (idempotent — existing files are
skipped, `--force` overwrites):

- publishes `config/cms.php` (environment-driven settings only: branding
  tenant, dev-login prefill, redirect tunables)
- publishes the migrations of both packages under their original file names —
  the site layer's (`tenants`, `tenant_user`, `tenant_invitations`, the menu
  tables, `redirects`/`not_found_logs`, the `users.is_superadmin` alter) and the
  engine's (`contents`, `fragments`, `layout_presets`, `versions` (content
  history), `resource_locks`). The two sets reference each other, and only those
  dates put them in an order that migrates; a second run adds only the files the
  app does not have yet
- writes `App\Models\{Content, Tenant, Fragment}` — thin models on the package
  traits, ready to extend
- writes `App\Providers\CmsServiceProvider` (registered in
  `bootstrap/providers.php`) — the structural engine wiring in code,
  Cashier-style: `Cms::useContentModel()` etc., plus optional block/site
  registration
- writes `App\Providers\Filament\PanelProvider` (registered in
  `bootstrap/providers.php`) — the complete admin panel: content + fragment
  resources, redirects, 404 log, layout presets, users, RichEditor stack,
  tenant branding, login redirect; panel options (path, vite theme) are set
  fluently on the Panel, Filament-style
- appends the tenant-scoped frontend routes (robots, sitemap, `/_content`,
  content catch-all) to `routes/web.php`
- runs `filament:assets`

Prefer wiring manually (or want to know what the pieces do)? Every step is
documented in [`docs/CUSTOMIZATION.md` §1–§2](docs/CUSTOMIZATION.md).

### 3. User model

The one file the installer won't touch. Add the CMS wiring to
`App\Models\User`:

```php
use Mmoollllee\Cms\Concerns\User\BelongsToTenants;

class User extends Authenticatable implements FilamentUser, HasDefaultTenant, HasTenants,
    \Mmoollllee\Cms\Contracts\User
{
    use BelongsToTenants;   // tenants()/roles + host-aware Filament tenancy methods
}
```

Keep `is_superadmin` **out of `$fillable`** — it is a global authorization
kill-switch; set it explicitly (factory state / seeder), never from request data.
Then create the first tenant + superadmin (e.g. via tinker) and open `/panel`
on the tenant's domain.

### 4. Content types, blocks & views (optional)

- **Content types:** site-specific types live in `app/Sites/<Name>/…` and are
  auto-discovered — blueprint + resource + three 3-line page classes per type
  ([`docs/CUSTOMIZATION.md` §3](docs/CUSTOMIZATION.md#3-site-extensions-blueprints--content-resources)).
  Without any, the package's `default.page`/`default.section` still give you a
  working sites + pages setup.
- **Project blocks:** register your block classes via
  `Cms::registerBlocks([...Cms::defaultBlocks(), MyBlock::class])` — the
  registry, the pickers and the section allowlists pick them up
  ([§8](docs/CUSTOMIZATION.md#8-blocks)). The package's opt-in `FragmentBlock`
  joins the same way; `Cms::templateEmbeds()` links what a template renders
  outside the builder (fragments, record lists) from the page editor.
- **Views:** the package ships brand-agnostic fallbacks for every frontend view
  (shells, content template, error pages, `<x-site.*>` components, block views) —
  your app overrides any of them by shipping the same view path, or publishes
  them as a starting point (`--tag=cms-frontend`, `--tag=cms-site-components`,
  `--tag=cms-blocks`).
- **Frontend JS:** the Alpine components those views bind against (`siteOnepager`,
  `siteChildNavigation`) ship as ES modules — architecture only (lazy loading,
  history, navigation context, menu state) — plus the opt-in `siteHeadroom` for a
  sticky app header that hides on the way down and returns on a small scroll up. Bundle them with your Vite build,
  register them on `alpine:init`, and layer brand behavior (scroll hints, hero
  fades, header measuring, …) on top via override factories and the viewport-state
  hooks ([`docs/CUSTOMIZATION.md` §10](docs/CUSTOMIZATION.md#10-frontend-views--js)):

  ```js
  // resources/js/app.js
  import { registerCmsFrontend } from '../../vendor/mmoollllee/filament-cms/resources/js/frontend/index.js';
  import onepagerOverrides from './site/onepager';   // your brand mixins (optional)

  document.addEventListener('alpine:init', () => {
      registerCmsFrontend(window.Alpine, { onepager: onepagerOverrides });
  });
  ```

  The bundle starts Alpine as well, and on a page with a form Livewire along with it;
  without that the form stays dead
  ([Livewire and Alpine](docs/CUSTOMIZATION.md#livewire-and-alpine)).

### 5. Assets + deploy

```bash
php artisan filament:assets   # Filament CSS/JS + the package's TipTap extensions
npm install && npm run build  # your vite panel theme + frontend assets
php artisan optimize:clear    # ⚠️ on every deploy — stale route/Filament caches 500
```

Tailwind skips `vendor/`. Register the package views and blocks (the section block among
them) in the frontend stylesheet; otherwise their classes are missing from the bundle:

```css
/* resources/css/app.css */
@source '../../vendor/mmoollllee/filament-cms/resources/views/**/*.blade.php';
@source '../../vendor/mmoollllee/filament-cms-core/resources/views/**/*.blade.php';
@source '../../vendor/mmoollllee/filament-cms-core/resources/blocks/**/*.blade.php';
```

Take out Laravel's own line for `storage/framework/views`: that cache holds the panel's views
too, so the stylesheet would depend on which pages had been opened before the build.

### Optional: Guidelines for AI agents

The package ships guidelines for [Laravel Boost](https://github.com/laravel/boost)
([`resources/boost/guidelines`](resources/boost/guidelines)): how to model content, when a
block of your own is worth it, which mistakes raise no error. They include those of
filament-cms-core, which needs no selection of its own. Boost adds them to the agent's
instructions (`CLAUDE.md`, `AGENTS.md`) once the package is selected:

```bash
php artisan boost:install   # new to Boost: select mmoollllee/filament-cms when it asks
php artisan boost:update    # already set up: select it here
```

⚠️ Run the command yourself, once per app. As a Composer script, `boost:update` never asks,
so a `composer update` alone does not add the guidelines. The selection is stored under
`packages` in `boost.json`; every later `boost:update` keeps them current.

### Optional: GDPR consent

The engine ships the *wiring* for a consent banner + content blocking — a
`<x-consent-control-banner>` slot in the site layout (with the boot config) and a
consent-gated iframe button in the RichEditor. It activates automatically **only if the
project installs the consent layer**. The CMS keeps **no** consent config of its own, so
each project (tenant) owns its categories, cookie settings and policy:

```bash
composer require mmoollllee/filament-consent-control
php artisan vendor:publish --tag=consent-control-config   # your categories, cookie + links
```

The runtime JS and overlay CSS are **bundled by the project** (the layout emits only the
inline boot config), so they ship with your Vite build instead of extra requests:

```js
// resources/js/app.js
import '../../vendor/mmoollllee/laravel-consent-control/resources/dist/js/consent-control.js';
```

```css
/* resources/css/app.css — overlay CSS + let Tailwind style the banner Blade */
@import '../../vendor/mmoollllee/laravel-consent-control/resources/dist/css/consent-message.css';
@source '../../vendor/mmoollllee/laravel-consent-control/resources/views/components/**/*.blade.php';
```

The banner inherits the site's design tokens and `.btn` component classes. To let visitors
**reopen the banner** (e.g. from the privacy policy page), place a button with the
`consent-control--open` class anywhere — the runtime binds it automatically:

```html
<button type="button" class="consent-control--open">Cookie-Einstellungen ändern</button>
```

Without the package, the banner and the RichEditor iframe button are simply absent — no
error. See
[`mmoollllee/filament-consent-control`](https://github.com/mmoollllee/filament-consent-control).

### Optional: Umami analytics

The engine ships the wiring for self-hosted [Umami](https://umami.is) via
[`mmoollllee/filami`](https://github.com/mmoollllee/filami). Once the package is
installed, every tenant automatically gets its own Umami website (created on tenant
registration, kept in sync on rename/domain change), the site layout renders the
cookie-less tracking snippet (production only by default), and a "Statistiken" page
joins the panel with per-tenant widgets: live visitors, visitors/pageviews/visit
time/bounce rate vs. the previous period, a visitors chart, the top pages and the
recorded events, all sharing one reporting-window select. The page and every widget
hide themselves while the package or credentials are missing — no error, no config
in the CMS itself, and the dashboard stays about the editorial work.

```json
"repositories": [
    { "type": "vcs", "url": "https://github.com/mmoollllee/filami" }
]
```

```bash
composer require mmoollllee/filami
php artisan vendor:publish --tag=cms-migrations   # three add_umami_* migrations
php artisan migrate
php artisan filami:sync                           # backfill websites for existing tenants
```

⚠️ `vendor:publish` skips a migration only when your app has it under the same
file name. Copies dated to the day of an earlier publish come again — check
`git status database/migrations` afterwards and delete anything unexpected.
Add `umami_url`, `umami_website_id` and `umami_replay` to your
tenant model's `$fillable` (plus `'umami_replay' => 'bool'` in `casts()`), or
the panel form discards them without an error.

Session replay and heatmaps load a second script and are gated behind a
consent category, which the CMS does **not** declare for you — see the consent
section above. Declare it in your `config/consent-control.php` and bump that
file's `version`, otherwise the recorder waits for a category your banner
never offers and stays inert forever.

```dotenv
UMAMI_URL=https://a.example.com
UMAMI_USERNAME=provisioner
UMAMI_PASSWORD=secret
```

Env is optional for plain tracking: each tenant can name its own Umami server
and website id under *Seiten-Einstellungen → Statistik*, which is all the
snippet needs — handy when a customer runs their own instance. The credentials
above stay global and gate only auto-provisioning and the dashboard widgets.

Deploying the Umami instance itself (Plesk + Docker Compose): see filami's
`docs/deploy-plesk.md`.

#### Events: phone/mail clicks and form conversions

The layout also ships `<x-filami::events />`, so clicks are counted wherever
they appear, with nothing to wire up: `tel:` and `mailto:` links (including the
ones an editor typed into rich text, which are obfuscated against scrapers and
carry `data-filami-event` instead), and any link leaving the site
(`outbound-click`, recorded with the target host).

A site served from several of its own domains can declare the others, and a
hop between them then counts as internal rather than outbound. Leaving it
unset is equally valid — a second domain is often its own destination, and a
visitor moving there is a result worth measuring:

```dotenv
UMAMI_INTERNAL_DOMAINS=example.com,shop.example.com
```

Public forms built on `AbstractTenantAwareForm` measure their funnel by naming
themselves:

```php
protected ?string $analyticsName = 'contact-form';

public function submit(): void
{
    // … validate, send …

    // Last line of submit(): only a submission that produced mail is a
    // conversion. A form that fails validation or trips the honeypot is not.
    $this->trackConversion(['type' => 'general']);
}
```

Render the attributes on the `<form>` tag and the other half follows — a
`contact-form-start` the first time a visitor touches any field, so the
`contact-form-submit` count reads as a completion rate:

```blade
<form wire:submit="submit" {!! $this->analyticsAttributes() !!}>
```

Both are no-ops when the form is unnamed or filami is absent, so the same
template works in either case.

⚠️ Event properties are stored next to the pageview in Umami. Pass categories
(which variant, which product), **never** anything about the sender — no name,
address, phone or message text. The events widget breaks an event down by these
properties, so whatever goes in is what an editor reads back out.

Editorial `mailto:`/`tel:` links are obfuscated against scrapers, so filami
cannot recognise them by their href. `SpamprotectHtml` labels them with
`data-filami-event` instead — deliberately not Umami's own `data-umami-event`,
whose click handler would fight the one that decrypts the address.

### Optional: Media library („Mediathek")

The engine ships the complete *wiring* for
[Filament Media Library Pro](https://filamentplugins.com/filament-media-library-pro)
(commercial, by Ralph J. Smit) as a WordPress-style per-tenant media library: panel page,
tenant-scoped driver + policies, picker fields on every media input (blocks, hero,
branding incl. favicon, per-content OG image), an extended preview action (arrow-key
navigation, inline PDF preview), default folders (Branding / Seiten / Dokumente), a usage
list and delete protection for every file, video conversion on upload and private file
paths. It activates automatically **only if the project installs the plugin**:

```bash
composer config 'repositories.ralphjsmit/*' composer https://satis.ralphjsmit.com
composer require ralphjsmit/laravel-filament-media-library spatie/laravel-medialibrary
php artisan vendor:publish --provider="Spatie\MediaLibrary\MediaLibraryServiceProvider" --tag=medialibrary-migrations
php artisan vendor:publish --tag=filament-media-library-migrations
php artisan migrate
```

The plugin needs a license (`auth.json` credentials for `satis.ralphjsmit.com` — also on
the deploy target, `auth.json` is usually gitignored) and its CSS imported into your
Filament theme:

```css
/* resources/css/filament/theme.css */
@import '../../../vendor/ralphjsmit/laravel-filament-media-library/resources/css/index.css';
```

**Server, queue, scheduler.** Uploads may be up to 128 MB (`CMS_MEDIA_MAX_UPLOAD_SIZE`, in
bytes or like `256M`)
— PHP's `upload_max_filesize`/`post_max_size` and nginx's `client_max_body_size` have to
allow as much. Videos are checked and converted by the queue worker (needs `ffmpeg` and
`ffprobe`, `--timeout=600` and a `retry_after` above it). Library files get an
unguessable directory by default; after updating, run `php artisan cms:media:secure`
once to move the files uploaded before (`--dry-run` lists every file that would move
with its old address, `--keep=<media ids>` leaves files other sites link to).

A fresh install has nothing to migrate. Older installs carried raw file paths in
blocks, payload, drafts and tenant branding; `cms:media:import` turned those into
media items and was deleted once every install reported zero. `MediaUrlResolver`
still resolves a stored path, so content that was never migrated keeps rendering.

**Recommended companion** — the free
[`mmoollllee/filament-media-library-extensions`](https://github.com/mmoollllee/filament-media-library-extensions)
adds the WordPress-grade picker UX: an upload button on every picker, inline/drag-and-drop
uploads with progress tiles, auto-selection of fresh uploads, and an extended preview
(arrow keys, PDF iframe, policy-aware URLs). The CMS wires it automatically when
installed (the default media driver switches to the extensions-aware subclass):

```jsonc
// composer.json — the package is distributed via GitHub, not Packagist:
{ "repositories": [{ "type": "vcs", "url": "https://github.com/mmoollllee/filament-media-library-extensions" }] }
```

```bash
composer require mmoollllee/filament-media-library-extensions
php artisan filament:assets   # ⚠️ also after every update — asset URLs are content-hashed
```

Without the plugin every media field falls back to the classic tenant-scoped
`FileUpload`, and stored path references keep rendering either way (the resolver
understands both). Wiring details + customization: [docs/CUSTOMIZATION.md §12](docs/CUSTOMIZATION.md).

## Testbench / demo

The package ships a standalone **two-tenant demo** under [`workbench/`](workbench)
(orchestra/testbench) that exercises every engine feature and **documents itself**: the
frontend is a marketing + documentation site for filament-cms, built with filament-cms.
Home (tenants, logins, feature matrix), *Features*, *Blocks* (live showcase incl. the
code that produces each block), *Customize* (the customization guide as seeded content)
and *HowTos* (custom blocks, TipTap extensions). The seeder
([`workbench/database/seeders/DatabaseSeeder.php`](workbench/database/seeders/DatabaseSeeder.php))
is written as executable documentation.

```bash
composer install                     # needs auth.json for packages.filamentphp.com
npm install                          # Playwright, for the browser tests (tests/Browser)
npx playwright install chromium webkit # …and the browsers it drives
composer test                        # vendor/bin/pest
composer test:webkit                 # the browser tests again, in WebKit (Safari's engine)
vendor/bin/testbench filament:assets # once after install — else the panel is unstyled
vendor/bin/testbench migrate:fresh   # migrate + seed the persistent serve DB
composer serve                       # http://127.0.0.1:8000
```

- **Frontend / docs site:** http://127.0.0.1:8000 — tenant A ("filament-cms",
  `site_key: marketing`, the branding source). http://localhost:8000 — tenant B
  ("Acme GmbH", `site_key: acme`) inherits A's branding: the multi-tenancy proof.
- **Admin panel:** http://127.0.0.1:8000/panel — edit the very content the site renders.
  Credentials are prefilled in local env: `admin@example.test` / `password`.


## Update-safety

Two Filament builder views are vendored (inline preview editing, inactive-block UI,
the block picker's clipboard entry, block-option badges — no extension points exist for
these; the picker also renders Filament's block groups, which its Blade view lacks;
dragging blocks between builders and copy & paste themselves come from
`mmoollllee/filament-builder-extensions`, without an override).
`tests/Feature/FilamentViewOverrideDriftTest.php` hashes the vendor originals and fails
with re-vendoring instructions whenever a Filament update touches them — see
[`docs/CUSTOMIZATION.md` §11](docs/CUSTOMIZATION.md#11-vendored-filament-view-overrides).
The views follow Filament 5.12.3; the CMS requires `filament/filament` `^5.12.1`.
Everything else extends supported APIs.

Rich text inside a section's blocks reaches Livewire as property paths deeper than the
10 levels Livewire allows by default (`payload.max_nesting_depth`), which would fail
every request of the editor. The `CmsServiceProvider` raises the limit to 40 — Filament's
rich-editor docs suggest 32 for a rich editor near the top of a form, the CMS's sit 8
levels deeper — unless the app's `config/livewire.php` allows more already or sets no
limit (`null`).


## Silent failure modes

Four things in this engine fail without an error message: the content saves, the
panel looks fine, and the site is simply wrong. They come up often enough to be
worth naming.

### Root blocks other than `section` disappear from the builder

`Cms::rootBlockAllowlist()` defaults to `['section']`. A `text` or `media` block
stored at the top level of `contents.blocks` still **renders on the site** —
`<x-site.content-blocks>` iterates whatever it finds — but the page builder does
not show it: Filament only builds a form for an item whose type is one of the
builder's blocks, so an editor can neither see nor change it. A plain save keeps
the hidden block where it is. Reordering the visible blocks does not: Filament's
reorder action puts every item it was not handed after the ones it was, so the
hidden block moves to the end of the page — a hero stored before the first
section then renders below it (checked against Filament 5.12).

Either wrap top-level content in a section block (what the builder expects), or
widen the allowlist for that site:

```php
Cms::allowRootBlocks('my-site', ['section', 'text', 'media']);
```

### The parent select offers sections that cannot work

On an onepager a record type without a page of its own (downloads, team members)
usually shows in exactly one section — the one whose template calls
`visibleChildren()`. Filed under any other section, a record saves cleanly, shows as
published, and the site never displays it. Declare which template lists the type:

```php
Cms::templateEmbeds('content.section-downloads', children: ['acme.download']);
```

The content form then offers only the sections whose template lists the type —
preselected and out of the way when there is one, required when there are several, the
full list while no section uses the template yet. Only the panel form narrows: the
saving hook enforces the tree's rules (same tenant, a listed type, no cycle), so imports
and code that set `parent_id` themselves can still file a record where it never shows.

### Legacy file paths in media fields erase themselves on save

`MediaField::image()/media()/document()` return a `MediaPicker` whenever the media
library is enabled, and the picker can only hydrate a library item id. Given a
plain storage path — seeded content, or data from before the library — it starts
empty, and saving writes that emptiness back over the path. The frontend hides the
problem until then, because `MediaUrlResolver::url()` maps legacy paths to
`/storage/…` perfectly well.

The one-time `cms:media:import` used to convert them; it has been removed. If an
install still shows raw paths in a picker, restore that command from the history
of this package (it was last present in v0.17.6) and run it once.

### `content`-scope layout presets never reach the frontend

`LayoutPresetResolver::resolve()` reads from a request cache that only
`preload()` fills, and all three frontend controllers call it with
`$content->blocks`. The `layout_preset_ids` on the content record itself are never
read, so a `content`-scope preset resolves to an empty string however correctly it
is configured.

Style a section wrapper from its own markup instead:

```css
.onepager-section:has(> .my-section) { padding: 0 }
```
