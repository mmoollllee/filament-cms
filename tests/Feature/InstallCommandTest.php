<?php

use Illuminate\Database\Events\MigrationEnded;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Mmoollllee\Cms\Filament\Pages\Tenancy\EditTenantProfilePage;
use Workbench\App\Models\User;

use function Orchestra\Testbench\default_migration_path;

/**
 * cms:install writes into the testbench skeleton (config, app/Models, routes,
 * bootstrap/providers.php, database/migrations). Everything is snapshotted and
 * restored so the scaffolding never leaks into other tests — published
 * migrations in particular would otherwise join every later migrate run.
 */
function installCommandSandbox(callable $callback): void
{
    $createdTargets = [
        config_path('cms.php'),
        app_path('Models/Content.php'),
        app_path('Models/Tenant.php'),
        app_path('Models/Fragment.php'),
        app_path('Providers/CmsServiceProvider.php'),
        app_path('Providers/Filament/PanelProvider.php'),
    ];

    $mutatedFiles = [
        base_path('routes/web.php'),
        app()->getBootstrapProvidersPath(),
    ];

    $backups = [];

    foreach ($mutatedFiles as $path) {
        $backups[$path] = File::exists($path) ? File::get($path) : null;
    }

    // The testbench skeleton ships no routes/web.php — seed an empty one so the
    // append path is exercised (a null backup deletes it again on cleanup).
    if (! File::exists(base_path('routes/web.php'))) {
        File::put(base_path('routes/web.php'), "<?php\n\nuse Illuminate\Support\Facades\Route;\n");
    }

    foreach ($createdTargets as $path) {
        File::delete($path);
    }

    $migrationsBefore = collect(File::files(database_path('migrations')))->map->getPathname();

    try {
        $callback();
    } finally {
        foreach ($createdTargets as $path) {
            File::delete($path);
        }

        foreach ($backups as $path => $content) {
            $content === null ? File::delete($path) : File::put($path, $content);
        }

        collect(File::files(database_path('migrations')))
            ->map->getPathname()
            ->diff($migrationsBefore)
            ->each(fn (string $path) => File::delete($path));
    }
}

it('scaffolds config, models, providers and frontend routes', function () {
    installCommandSandbox(function () {
        $this->artisan('cms:install')->assertSuccessful();

        expect(File::exists(config_path('cms.php')))->toBeTrue()
            ->and(File::exists(app_path('Models/Content.php')))->toBeTrue()
            ->and(File::exists(app_path('Models/Tenant.php')))->toBeTrue()
            ->and(File::exists(app_path('Models/Fragment.php')))->toBeTrue()
            ->and(File::exists(app_path('Providers/CmsServiceProvider.php')))->toBeTrue()
            ->and(File::exists(app_path('Providers/Filament/PanelProvider.php')))->toBeTrue();

        // The scaffolded CMS provider registers the models in code (the published
        // config carries only environment-driven settings) …
        expect(File::get(app_path('Providers/CmsServiceProvider.php')))
            ->toContain('Cms::useContentModel(Content::class)')
            ->toContain('Cms::useTenantModel(Tenant::class)')
            ->toContain('Cms::useFragmentModel(Fragment::class)');
        expect(File::get(config_path('cms.php')))->toContain('CMS_DEV_LOGIN_EMAIL');

        // … the scaffolded models adopt the package traits (not copied code) …
        // Draft/preview AND versioning ship enabled: the scaffolded models must
        // adopt the traits, or fresh installs silently lose those features.
        $contentModel = File::get(app_path('Models/Content.php'));
        $fragmentModel = File::get(app_path('Models/Fragment.php'));

        expect(File::get(app_path('Models/Tenant.php')))->toContain('use InheritsBranding;')
            ->and($contentModel)->toContain('use GeneratesPathAndSlug;', 'use HasDraft;', 'use HasVersions;')
            ->and($fragmentModel)->toContain('use HasDraft;', 'use HasVersions;');

        // … the frontend catch-all is appended and both providers registered.
        expect(File::get(base_path('routes/web.php')))->toContain('ContentShowController');
        expect(File::get(app()->getBootstrapProvidersPath()))
            ->toContain('App\Providers\CmsServiceProvider::class')
            ->toContain('App\Providers\Filament\PanelProvider::class');
    });
});

it('scaffolds a tenant model that accepts every column the settings page saves', function () {
    // A column missing from $fillable is dropped by update() without an error,
    // so the settings page would show the field and discard its value. As a
    // superadmin, the page saves the domain too.
    $this->actingAs(User::factory()->superadmin()->create());
    $page = app(EditTenantProfilePage::class);
    $savedColumns = (new ReflectionMethod($page, 'tenantFields'))->invoke($page);

    installCommandSandbox(function () use ($savedColumns) {
        $this->artisan('cms:install')->assertSuccessful();

        // Read rather than loaded: the testbench does not autoload App\.
        preg_match('/\$fillable = \[(.*?)\];/s', File::get(app_path('Models/Tenant.php')), $fillable);
        // A column only counts when it is not commented out.
        preg_match_all("/'(\w+)'/", (string) preg_replace('~//.*$~m', '', $fillable[1]), $fillableColumns);

        // HasSpamQuestions makes its own column fillable.
        expect([...$fillableColumns[1], 'spam_questions'])->toContain(...$savedColumns);
    });
});

it('skips existing files unless --force is given', function () {
    installCommandSandbox(function () {
        File::ensureDirectoryExists(app_path('Models'));
        File::put(app_path('Models/Tenant.php'), '<?php // custom tenant');

        $this->artisan('cms:install')
            ->expectsOutputToContain('skipped')
            ->assertSuccessful();

        expect(File::get(app_path('Models/Tenant.php')))->toBe('<?php // custom tenant');

        $this->artisan('cms:install', ['--force' => true])->assertSuccessful();

        expect(File::get(app_path('Models/Tenant.php')))->toContain('use InheritsBranding;');
    });
});

it('does not duplicate the frontend routes on a second run', function () {
    installCommandSandbox(function () {
        $this->artisan('cms:install')->assertSuccessful();
        $this->artisan('cms:install')->assertSuccessful();

        expect(substr_count(File::get(base_path('routes/web.php')), 'content.show'))->toBe(1);
    });
});

/**
 * The migration files $install adds to the app, in file-name order.
 *
 * @return list<string>
 */
function migrationsPublishedBy(callable $install): array
{
    $before = File::glob(database_path('migrations/*.php'));

    $install();

    return array_values(array_diff(File::glob(database_path('migrations/*.php')), $before));
}

/**
 * The foreign keys on the connection whose target table does not exist, as
 * "table.column → target".
 *
 * @return list<string>
 */
function foreignKeysWithoutTarget(string $connection): array
{
    $schema = Schema::connection($connection);
    $tables = array_column($schema->getTables(), 'name');
    $missing = [];

    foreach ($tables as $table) {
        foreach ($schema->getForeignKeys($table) as $foreignKey) {
            if (! in_array($foreignKey['foreign_table'], $tables, true)) {
                $missing[] = $table.'.'.implode(',', $foreignKey['columns']).' → '.$foreignKey['foreign_table'];
            }
        }
    }

    return $missing;
}

it('publishes the migrations of both packages under their own names, and none again on a later run', function () {
    installCommandSandbox(function () {
        $shipped = array_map('basename', [
            ...File::glob(__DIR__.'/../../database/migrations/*.php'),
            ...File::glob(cms_core_path('database/migrations/*.php')),
        ]);
        sort($shipped);

        $published = migrationsPublishedBy(function () {
            $this->artisan('cms:install')->assertSuccessful();
        });
        $this->travel(1)->minute();
        $publishedAgain = migrationsPublishedBy(function () {
            $this->artisan('cms:install')->assertSuccessful();
        });

        expect(array_map('basename', $published))->toBe($shipped)
            ->and($publishedAgain)->toBe([]);
    });
});

it('publishes a schema that a fresh database migrates in file-name order', function () {
    installCommandSandbox(function () {
        $published = migrationsPublishedBy(function () {
            $this->artisan('cms:install')->assertSuccessful();
        });

        config(['database.connections.fresh' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]]);

        // SQLite creates a foreign key to a table that does not exist yet, where
        // MariaDB refuses the statement — so after each migration, every foreign
        // key must point at a table an earlier migration created.
        $foreignKeysAhead = [];

        Event::listen(MigrationEnded::class, function () use (&$foreignKeysAhead): void {
            array_push($foreignKeysAhead, ...foreignKeysWithoutTarget('fresh'));
        });

        $this->artisan('migrate', [
            '--database' => 'fresh',
            '--path' => [default_migration_path(), ...$published],
            '--realpath' => true,
        ])->assertSuccessful();

        expect(array_values(array_unique($foreignKeysAhead)))->toBe([])
            ->and(DB::connection('fresh')->table('migrations')->pluck('migration')->all())
            ->toContain(...array_map(fn (string $path): string => basename($path, '.php'), $published));
    });
});
