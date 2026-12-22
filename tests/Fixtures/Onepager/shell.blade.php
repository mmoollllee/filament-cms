{{-- The onepager of the browser tests, see OnepagerFixture. The bindings on <main>
     are the package shell's (resources/views/frontend/onepager.blade.php). --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }}</title>
    <style>
        body { margin: 0; font: 16px/1.5 system-ui, sans-serif; }
        h2 { margin: 0; }
        .site-header { position: sticky; top: 0; z-index: 1; height: {{ \Mmoollllee\Cms\Tests\Fixtures\Onepager\OnepagerFixture::HEADER_HEIGHT }}px; background: #fff; }
        .site-header nav { display: flex; flex-wrap: wrap; gap: 0 8px; font-size: 10px; }
        .onepager-section { scroll-margin-top: {{ \Mmoollllee\Cms\Tests\Fixtures\Onepager\OnepagerFixture::HEADER_HEIGHT }}px; }
        .placeholder { height: {{ \Mmoollllee\Cms\Tests\Fixtures\Onepager\OnepagerFixture::PLACEHOLDER_HEIGHT }}px; }
        footer { height: {{ \Mmoollllee\Cms\Tests\Fixtures\Onepager\OnepagerFixture::FOOTER_HEIGHT }}px; }
        @if ($screenTall)
            .sections { display: flex; flex-direction: column; gap: 32px; }
            .onepager-section { min-height: 100vh; }
        @endif
    </style>
    {{-- The key the spam-protected contact links decrypt with, as the package layout renders it. --}}
    @spamprotectKey
    <script type="importmap">{!! json_encode(['imports' => $importMap], JSON_UNESCAPED_SLASHES) !!}</script>
    <script>
        // The browser plugin records `error` events only; a promise the runtime leaves
        // rejected (its opening jump runs in one) counts as a JavaScript error too.
        window.addEventListener('unhandledrejection', (event) => window.__pestBrowser?.jsErrors.push({
            message: String(event.reason?.stack ?? event.reason),
            filename: '',
            lineno: 0,
            colno: 0,
        }));

        // Sections that take their time to arrive from the endpoint (OnepagerFixture::$delays).
        (() => {
            const delays = @json((object) $delays);
            const fetch = window.fetch;

            window.fetch = (url, options) => {
                const delay = delays[new URL(url, window.location.href).searchParams.get('path')];

                return delay
                    ? new Promise((resolve) => setTimeout(resolve, delay)).then(() => fetch(url, options))
                    : fetch(url, options);
            };
        })();
    </script>
</head>
<body>
    <main
        id="site-onepager"
        data-content-endpoint="/onepager-content"
        x-data="siteOnepager($el)"
        x-on:click.capture="handleLinkClick($event)"
        x-on:scroll.window.passive="onScroll()"
        x-on:resize.window.passive="onResize()"
        x-on:hashchange.window="handlePopstate()"
        x-on:popstate.window="handlePopstate()"
    >
        <header class="site-header">
            <nav>
                @foreach ($sections as $section)
                    <a href="{{ $section['path'] }}">{{ $section['label'] }}</a>
                    @foreach ($section['anchors'] as $anchor)
                        <a href="{{ $section['path'] }}#{{ $anchor }}">{{ \Illuminate\Support\Str::headline($anchor) }}</a>
                    @endforeach
                @endforeach
            </nav>
        </header>

        <div class="sections">
            @foreach ($sections as $section)
                <div
                    class="onepager-section"
                    data-path="{{ $section['path'] }}"
                    data-navigation="null"
                    data-loaded="{{ $section['content'] !== null ? 'true' : 'false' }}"
                    data-title="{{ $section['label'] }}"
                    data-label="{{ $section['label'] }}"
                >
                    @if ($section['content'] !== null)
                        {!! $section['content'] !!}
                    @else
                        <div class="placeholder"><a href="{{ $section['path'] }}">{{ $section['label'] }}</a></div>
                    @endif
                </div>
            @endforeach
        </div>

        <footer></footer>
    </main>

    <script type="module">
        import { registerCmsFrontend } from '/onepager-js/index.js';
        @if ($alpine)
            // Alpine as apps start it, from Livewire's ES module: without a script config
            // on the page, Livewire starts it on DOMContentLoaded.
            import '/onepager-js/livewire.esm.js';
        @endif

        document.addEventListener('alpine:init', () => registerCmsFrontend(window.Alpine));
    </script>
</body>
</html>
