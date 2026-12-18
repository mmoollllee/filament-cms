{{--
    The site menu as a modal panel at full height on the right — what the burger
    opens. A native <dialog> opened with showModal(): the browser keeps focus in
    it, closes it on Esc, makes the page behind inert and hands focus back to the
    menu button. It follows `menuOpen` of the shell's Alpine scope (siteOnepager,
    or siteChildNavigation on a standalone page), so the menu button calls
    toggleMenu(), and an onepager link closes the panel on its way to the section
    (navigateToSection() → closeMenu()).

    <x-cms::site.menu-panel :section-links="$sectionLinks" :legal-links="$legalLinks" />

    Extend it with slots instead of copying it: `brand` replaces the logo next to
    the close button, the default slot replaces the menu (the entries of
    `partials.header-flyout` otherwise), `footer` adds a block below it. Style it
    through its classes (menu-panel, menu-panel__header, __brand, __close, __body,
    __footer) or with classes of your own: the attributes land on the <dialog>,
    and `--menu-panel-width` sets its width.
--}}
@props([
    'id' => 'site-menu',
    'label' => null,
    'tenant' => null,
    'sectionLinks' => [],
    'socialLinks' => [],
    'legalLinks' => [],
])

<dialog
    id="{{ $id }}"
    aria-label="{{ $label ?? __('cms::frontend.main_menu') }}"
    {{ $attributes->class([
        // Full height on the right; the UA styles of a modal dialog centre it. Clickable
        // also inside a floating header that lets clicks through (pointer-events: none).
        'menu-panel pointer-events-auto fixed inset-y-0 right-0 left-auto m-0 h-dvh max-h-none w-[var(--menu-panel-width,min(24rem,calc(100vw-3rem)))] max-w-none overflow-y-auto overscroll-contain border-0 bg-white p-0 text-inherit shadow-2xl',
        // Slides in and out; display and overlay keep it in the top layer meanwhile.
        'translate-x-full transition-[translate,overlay,display] transition-discrete duration-300 ease-out open:translate-x-0 starting:open:translate-x-full motion-reduce:transition-none',
        'backdrop:bg-black/25 backdrop:backdrop-blur-xs',
    ]) }}
    {{-- The page behind keeps still while the panel is open. --}}
    x-effect="menuOpen ? ($el.open || $el.showModal()) : ($el.open && $el.close()); document.documentElement.style.overflow = menuOpen ? 'hidden' : ''"
    x-on:close="closeMenu()"
    {{-- A click on the backdrop reaches the dialog itself: everything inside sits in __inner. --}}
    x-on:click="if ($event.target === $el) closeMenu()"
>
    <div class="menu-panel__inner flex min-h-full flex-col">
        <div class="menu-panel__header flex items-center justify-between gap-4 px-5 py-3">
            <div class="menu-panel__brand min-w-0">
                @if (isset($brand))
                    {{ $brand }}
                @else
                    @php
                        // Only for the logo: resolving it reads the branding tenant, which a
                        // brand of the app's own leaves out.
                        $tenant ??= app(\Mmoollllee\Cms\Support\Tenancy\CurrentTenant::class)->get();
                        $logoUrl = $tenant?->resolvedMainLogoUrl();
                    @endphp

                    <a href="/" class="block">
                        @if (filled($logoUrl))
                            <img src="{{ $logoUrl }}" alt="{{ $tenant->displayName() }}" class="h-10 w-auto max-w-full object-contain object-left">
                        @else
                            <span class="font-bold">{{ $tenant?->displayName() }}</span>
                        @endif
                    </a>
                @endif
            </div>

            {{-- Focus starts here when the panel opens: one Tab on, the first entry. --}}
            <button
                type="button"
                class="menu-panel__close inline-grid size-11 shrink-0 cursor-pointer place-items-center rounded-full"
                autofocus
                x-on:click="closeMenu()"
            >
                <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12" /></svg>
                <span class="sr-only">{{ __('cms::frontend.menu_close') }}</span>
            </button>
        </div>

        <div class="menu-panel__body flex-1 px-5 py-4">
            @if (! $slot->hasActualContent())
                @include('partials.header-flyout', ['embedded' => true])
            @else
                {{ $slot }}
            @endif
        </div>

        @isset($footer)
            <div class="menu-panel__footer px-5 pb-8">
                {{ $footer }}
            </div>
        @endisset
    </div>
</dialog>
