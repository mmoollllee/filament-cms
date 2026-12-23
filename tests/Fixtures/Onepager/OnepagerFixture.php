<?php

namespace Mmoollllee\Cms\Tests\Fixtures\Onepager;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Router;
use Illuminate\Support\Str;
use Livewire\LivewireServiceProvider;
use ReflectionClass;

/**
 * An onepager for the browser tests: the section protocol of the package shell
 * (resources/views/frontend/onepager.blade.php) — `.onepager-section` elements with
 * their data attributes, placeholders, an endpoint the sections load from — driven
 * by the package's frontend runtime (resources/js/frontend) the way an app bundles
 * it, with Alpine from Livewire's ES module. The sections are as tall as the test
 * says: what an app's own shell leaves to the CSS of their content.
 *
 * A test binds an instance (`app()->instance(OnepagerFixture::class, …)`) and visits
 * one of its sections; the routes answer from the instance bound at the time.
 */
final class OnepagerFixture
{
    /** The sticky header; sections keep this far from the top when scrolled to. */
    public const HEADER_HEIGHT = 56;

    /** A section that has not loaded yet: small, as an app's own shell may keep it. */
    public const PLACEHOLDER_HEIGHT = 160;

    public const FOOTER_HEIGHT = 200;

    public const SHELL = __DIR__.'/shell.blade.php';

    /**
     * @param  array<string, int>  $sections  path (under /onepager/) => height of the section's content in px
     * @param  bool  $screenTall  sections and placeholders at least one screen tall, 32px apart: the package shell
     * @param  bool  $preloaded  every section rendered with its content, none left to load
     * @param  array<string, array<string, int>>  $anchors  path => [id => offset in px from the top of the section's content]: anchors the header links to
     * @param  array<string, int>  $delays  path => how many ms the section takes to arrive from the endpoint
     * @param  array<string, string>  $html  path => markup the section's content carries besides its heading
     * @param  bool  $alpine  false: Alpine never arrives, as before an app's own chunk for it has loaded
     */
    public function __construct(
        public readonly array $sections,
        public readonly bool $screenTall = false,
        public readonly bool $preloaded = false,
        public readonly array $anchors = [],
        public readonly array $delays = [],
        public readonly array $html = [],
        public readonly bool $alpine = true,
    ) {}

    public static function routes(Router $router): void
    {
        $router->get('/onepager/{section}', fn (string $section): string => app(self::class)->shell('/onepager/'.$section));
        $router->get('/onepager-content', fn (Request $request): string => app(self::class)->content((string) $request->query('path')));
        $router->get('/onepager-js/{module}', fn (string $module): Response => self::module($module))
            ->where('module', '[a-z.-]+\.js');
    }

    public function shell(string $currentPath): string
    {
        abort_unless(array_key_exists($currentPath, $this->sections), 404);

        return view()->file(self::SHELL, [
            'title' => $this->label($currentPath),
            'sections' => array_map(fn (string $path): array => [
                'path' => $path,
                'label' => $this->label($path),
                'anchors' => array_keys($this->anchors[$path] ?? []),
                'content' => ($this->preloaded || $path === $currentPath) ? $this->content($path) : null,
            ], array_keys($this->sections)),
            'screenTall' => $this->screenTall,
            'delays' => $this->delays,
            'alpine' => $this->alpine,
            'importMap' => self::importMap(),
        ])->render();
    }

    /** A section's HTML, as the endpoint hands it to the runtime and the shell renders it in place. */
    public function content(string $path): string
    {
        abort_unless(array_key_exists($path, $this->sections), 404);

        $anchors = array_map(
            fn (string $id, int $offset): string => sprintf('<p id="%s" style="position: absolute; top: %dpx; margin: 0">%s</p>', e($id), $offset, e(Str::headline($id))),
            array_keys($this->anchors[$path] ?? []),
            $this->anchors[$path] ?? [],
        );

        return sprintf(
            '<div class="content" style="position: relative; height: %dpx"><h2>%s</h2>%s%s</div>',
            $this->sections[$path],
            e($this->label($path)),
            $this->html[$path] ?? '',
            implode('', $anchors),
        );
    }

    private function label(string $path): string
    {
        return Str::headline(basename($path));
    }

    /**
     * The runtime's modules import each other without an extension (`./navigation-shared`),
     * as a bundler resolves them; the browser finds the files through this map.
     *
     * @return array<string, string>
     */
    public static function importMap(): array
    {
        $modules = array_map(fn (string $file): string => basename($file, '.js'), glob(self::runtimePath('*.js')));

        return array_combine(
            array_map(fn (string $module): string => '/onepager-js/'.$module, $modules),
            array_map(fn (string $module): string => '/onepager-js/'.$module.'.js', $modules),
        );
    }

    private static function module(string $module): Response
    {
        $file = $module === 'livewire.esm.js'
            ? dirname((new ReflectionClass(LivewireServiceProvider::class))->getFileName(), 2).'/dist/livewire.esm.js'
            : self::runtimePath($module);

        abort_unless(is_file($file), 404);

        return response((string) file_get_contents($file), 200, ['Content-Type' => 'text/javascript']);
    }

    private static function runtimePath(string $file): string
    {
        return dirname(__DIR__, 3).'/resources/js/frontend/'.$file;
    }
}
