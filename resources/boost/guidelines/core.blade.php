{{-- Boost skips indirect dependencies, so the engine's guidelines are rendered in here. Its rules belong in filament-cms-core, the site layer's below. --}}
{!! file_get_contents(\Composer\InstalledVersions::getInstallPath('mmoollllee/filament-cms-core').'/resources/boost/guidelines/core.blade.php') !!}

# filament-cms

- `mmoollllee/filament-cms` builds this application's websites and their panel on that engine; the rules above apply here as well. When you update it, read the "Upgrading" notes in `vendor/mmoollllee/filament-cms/README.md`.

## Views and Forms

- Customize with `Cms::` registrations, component slots and the overrides of `registerCmsFrontend()` first, then override single views. Never publish all package views at once: a published copy no longer receives updates.
- Read company data with `$tenant->resolvedSiteSetting()`, and logos and colors with the other `resolved…()` methods. The plain column is empty where a tenant inherits the value.
- A site setting of your own that a tenant inherits shows the inherited value as its placeholder, in a subclass of `EditTenantProfilePage`: `->fallbackPlaceholder(fn (): string => $this->resolvedTextPlaceholder('emergency_phone'))`. The engine's rules on defaults in forms apply.
- If a template lists the page's own children (`visibleChildren()`), declare their types in the `children` of `Cms::templateEmbeds()`. Otherwise editors can file entries under pages that never show them.
- Extend `AbstractTenantAwareForm` for public forms, and call its helpers for the honeypot, the rate limit and the recipient in `submit()`. Never put anything about the sender into an analytics event.

## Design and CSS

- The primary color comes from the tenant's settings. At runtime `SiteTokens` overrides `--color-primary` and the tokens derived from it on the `<body>`, so changing those in the CSS has no effect. Every other brand value belongs in `resources/css/site/_design-tokens.css`.
- Mix further shades and shadows of the primary color in the rule that uses them, from `var(--color-primary)`. A copy of the color does not follow the tenant's settings, and neither does a token on `:root`.
- Style shared classes such as `.btn` and `.card` directly, not behind a project wrapper, and in a stylesheet that both `app.css` and the panel theme import. Otherwise the panel's previews look different from the website.
- In an app with several sites, scope a design that only one of them has with `[data-site='{site_key}']`.
- Tailwind skips `vendor/` and the database: a package with classes of its own needs an `@source` line, and the classes of layout presets and menu items belong in `resources/css/site/_dynamic-classes.css`.
- Layout presets of the scope `content` have no effect on the website. Style the section's wrapper in the CSS instead.

## Onepager and Browser Tests

- The onepager loads its sections later. Delegate events to the document, use Alpine components, or set a section up when it dispatches `cms:section-loaded`.
- In browser tests, wait until the opening scroll is over and the section is loaded, not for a fixed time.
- Spam-protected links open over HTTPS or on localhost only. On a local `http://` domain, a link that stays closed is not a bug.
