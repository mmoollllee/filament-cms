<?php

/*
 * versionable.css (mmoollllee/filament-cms-core) is a hand-precompiled copy of the
 * filament-versionable plugin's Tailwind-source CSS (the CMS panels run
 * without a custom vite theme, so @apply is unavailable). Same convention as
 * FilamentViewOverrideDriftTest: pin the vendor original's hash so a plugin
 * update that changes the diff styles fails LOUDLY here instead of shipping
 * unstyled revisions diffs to every consumer panel.
 *
 * On failure: diff vendor/mansoor/filament-versionable/resources/css/plugin.css
 * against the previous baseline, re-derive filament-cms-core:resources/css/versionable.css
 * (translate @apply to plain CSS, keep the .dark variants), then update the
 * baseline hash below.
 */

// v5.2: the diff cells follow the locale's direction, and <bdi> runs wrap without
// breaking words.
const VERSIONABLE_PLUGIN_CSS_BASELINE = 'bb582c52cef3af7f2e5733a87f23c427';

it('pins the vendor plugin.css the precompiled versionable.css was derived from', function () {
    $vendorCss = dirname(__DIR__, 2).'/vendor/mansoor/filament-versionable/resources/css/plugin.css';

    expect(md5_file($vendorCss))->toBe(VERSIONABLE_PLUGIN_CSS_BASELINE);
});

/*
 * The precompiled CSS above only covers the diff TABLE. The page around it is the
 * plugin's own Blade view, whose Tailwind utilities exist in a consumer panel only
 * while the engine's filament-cms-core.css points a @source at the plugin's views and
 * filament-cms.css imports that file — drop either and the revisions page loses its
 * whole grid/spacing layout, silently and only in the build.
 *
 * Tailwind resolves the paths lexically from where the app's vendor dir holds the
 * files, without following symlinks, so the check does the same from
 * vendor/mmoollllee/filament-cms-core.
 */
it('registers the plugin views as a tailwind source of the theme glue', function () {
    expect((string) file_get_contents(dirname(__DIR__, 2).'/resources/css/filament-cms.css'))
        ->toContain("@import '../../../filament-cms-core/resources/css/filament-cms-core.css';");

    preg_match_all(
        "/@source '([^']*mansoor\/filament-versionable[^']*)';/",
        (string) file_get_contents(cms_core_path('resources/css/filament-cms-core.css')),
        $matches,
    );

    expect($matches[1])->not->toBeEmpty();

    $vendorCssDirectory = dirname(__DIR__, 2).'/vendor/mmoollllee/filament-cms-core/resources/css';

    $scannedViews = collect($matches[1])
        ->map(fn (string $glob): string => lexicalPath($vendorCssDirectory.'/'.strstr($glob, '**', before_needle: true)))
        ->filter(fn (string $directory): bool => file_exists($directory.'/views/revisions-page.blade.php'));

    expect($scannedViews)->not->toBeEmpty();
});

/** Resolve `.` and `..` segments by name, the way Node's path.resolve does. */
function lexicalPath(string $path): string
{
    $segments = [];

    foreach (explode('/', $path) as $segment) {
        if ($segment === '..') {
            array_pop($segments);
        } elseif ($segment !== '.' && $segment !== '') {
            $segments[] = $segment;
        }
    }

    return '/'.implode('/', $segments);
}
