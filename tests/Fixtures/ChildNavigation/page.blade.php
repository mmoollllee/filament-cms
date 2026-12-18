{{-- The standalone page of the browser tests, see ChildNavigationFixture. --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Child page</title>
    <style>
        body { margin: 0; font: 16px/1.5 system-ui, sans-serif; }
        header { position: sticky; top: 0; height: 56px; background: #fff; }
        .tall { height: 1500px; }
    </style>
    <script type="importmap">{!! json_encode(['imports' => $importMap], JSON_UNESCAPED_SLASHES) !!}</script>
</head>
<body>
    <div x-data="siteChildNavigation($el, {})">
        <a href="#inhalt">Zum Inhalt springen</a>

        <header>
            <nav>
                <a href="/">Start</a>
                <a href="#kontakt">Kontakt</a>
            </nav>
        </header>

        <main id="inhalt" tabindex="-1">
            <div class="tall"><a href="/eins">Eins</a></div>
            <h2 id="kontakt">Kontakt</h2>
            <a href="/zwei">Zwei</a>
            <div class="tall"></div>
        </main>
    </div>

    <script type="module">
        import { registerCmsFrontend } from '/onepager-js/index.js';
        // Alpine as apps start it, from Livewire's ES module (see the onepager fixture).
        import '/onepager-js/livewire.esm.js';

        document.addEventListener('alpine:init', () => registerCmsFrontend(window.Alpine));
    </script>
</body>
</html>
