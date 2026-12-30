@props([
    'content' => null,
    'tenant' => null,
    'initialBreadcrumbs' => [],
])

@php
    // Anonymous components don't inherit the caller's locals, so resolve the tenant
    // ourselves (explicit prop → request-scoped singleton) instead of assuming it.
    $tenant ??= app(\Mmoollllee\Cms\Support\Tenancy\CurrentTenant::class)->get();
    // Shared title source with <x-site.seo-head>: meta.seo_title override first.
    $pageTitle = \Mmoollllee\Cms\Support\Seo\SeoHead::title($content ?? null, $tenant);
    $pageDescription = data_get($content ?? null, 'meta.seo_description')
        ?: $tenant->resolvedDefaultSeoDescription();
    // The tenant's design tokens — the same set the panel injects, so builder
    // previews and the live site cannot drift apart (see SiteTokens).
    $siteBrandingStyle = \Mmoollllee\Cms\Support\Branding\SiteTokens::inlineStyle($tenant);
@endphp
<!DOCTYPE html>
<html lang="{{ $tenant->default_locale ?: app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $pageTitle }}</title>

    <x-site.favicon />

    @if (filled($pageDescription))
        <meta name="description" content="{{ $pageDescription }}">
    @endif
    <x-site.seo-head :content="$content ?? null" :breadcrumbs="$initialBreadcrumbs ?? []" />
    {{-- Livewire injects these rules (wire:loading, wire:offline, …) only into a
         response that rendered a component. On a onepager the first response often
         renders none: a form arrives later with its section, and without the rules
         its wire:loading text stays on screen. Emitting them here covers every page. --}}
    @livewireStyles
    {{-- Test suites without a Vite build stub this via withoutVite() (package
         TestCase + app Pest.php, non-browser suites); Pest browser tests keep
         the real bundle and fail loudly when no manifest was built. --}}
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @spamprotectKey

    {{-- Optional Umami analytics, tracker + custom events. Cookie-less by
         default, so no consent gate; UMAMI_CONSENT_CATEGORY adds one, and
         session recording is gated separately. --}}
    <x-site.analytics-head :tenant="$tenant" />
</head>
{{-- data-site: the hook a site-specific CSS rule scopes itself with. It sits on
     <body> rather than on the page shell because the floating header and its
     flyout render outside that shell — and every tenant of an install is served
     by the same CSS bundle, so a rule written for one site reaches all of them
     unless it says which site it belongs to. --}}
<body
    class="site min-h-screen antialiased text-white"
    data-site="{{ $tenant->site_key }}"
    style="{{ $siteBrandingStyle }}"
>
    {{ $slot }}

    @include('cms::partials.preview-badge')

    {{-- Optional GDPR consent layer: rendered only when the project installs
         mmoollllee/filament-consent-control (which pulls in laravel-consent-control).
         The CMS engine wires the banner + runtime boot; the consent config and
         styling live in the project, not here (multi-tenant friendly).
         Guard on the LOADED provider (not class_exists): in dev/testbench setups
         the class can sit in the vendor dir without the app registering it. --}}
    @if (filled(app()->getProviders(\Mmoollllee\LaravelConsentControl\LaravelConsentControlServiceProvider::class)))
        {{-- x-dynamic-component: resolved at RUNTIME — a static <x-consent-control-banner>
             tag would already fail at Blade compile time in installs without the package. --}}
        <x-dynamic-component :component="'consent-control-banner'" />
        {{-- Boot config only: the project bundles the runtime JS + overlay CSS itself
             (Vite imports from the vendor dist) and Tailwind styles the banner Blade
             via @source — see the CMS README's "GDPR consent" section. --}}
        <x-dynamic-component :component="'consent-control-scripts'" :assets="false" />
    @endif
    @stack('scripts')
    {{-- Last: by now every component of the page has rendered. --}}
    @include('cms::partials.livewire-script-config')
</body>
</html>
