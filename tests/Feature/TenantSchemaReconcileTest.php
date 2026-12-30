<?php

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Workbench\App\Models\Tenant;

it('adds columns missing from a legacy tenants table', function () {
    Schema::disableForeignKeyConstraints();
    Schema::drop('tenants');

    // tenants as created by an early revision of create_tenants_table,
    // before mail_logo_path & friends were edited into it.
    Schema::create('tenants', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('site_key')->unique();
        $table->string('primary_domain')->unique();
        $table->string('brand_name')->nullable();
        $table->string('logo_path')->nullable();
        $table->string('primary_color')->nullable();
        $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
        $table->timestamps();
    });

    $migration = require dirname(__DIR__, 2).'/database/migrations/2026_07_15_090000_add_missing_tenant_columns.php';
    $migration->up();

    Schema::enableForeignKeyConstraints();

    expect(Schema::hasColumns('tenants', [
        'mail_logo_path',
        'secondary_logo_path',
        'favicon_path',
        'visibility',
        'contact_fax',
        'spam_questions',
    ]))->toBeTrue();
});

it('is a no-op on an up-to-date tenants table', function () {
    $before = Schema::getColumnListing('tenants');

    $migration = require dirname(__DIR__, 2).'/database/migrations/2026_07_15_090000_add_missing_tenant_columns.php';
    $migration->up();

    expect(Schema::getColumnListing('tenants'))->toBe($before);
});

it('drops the footer text from a tenants table created with it', function () {
    Schema::table('tenants', function (Blueprint $table): void {
        $table->text('footer_text')->nullable();
    });
    $tenant = Tenant::factory()->create(['brand_name' => 'Bleibt']);

    $migration = require dirname(__DIR__, 2).'/database/migrations/2026_12_22_100000_drop_footer_text_from_tenants_table.php';
    $migration->up();
    // A fresh install never had the column: the second run finds the table that way.
    $migration->up();

    expect(Schema::hasColumn('tenants', 'footer_text'))->toBeFalse()
        ->and($tenant->fresh()->brand_name)->toBe('Bleibt');
});

it('lets a site go without a language and a redirect without a status, and keeps what is stored', function () {
    // Its own connection: SQLite rebuilds the table, and only outside of the test's
    // transaction can it do so without deleting what belongs to a site along with it.
    config(['database.connections.upgraded' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]]);
    $migration = require dirname(__DIR__, 2).'/database/migrations/2026_12_24_100000_allow_empty_locale_and_redirect_status.php';

    DB::usingConnection('upgraded', function () use ($migration): void {
        Schema::create('tenants', function (Blueprint $table): void {
            $table->id();
            $table->string('default_locale')->default('de');
        });
        Schema::create('redirects', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('status_code')->default(302);
        });
        DB::table('tenants')->insert(['id' => 1, 'default_locale' => 'en']);
        DB::table('redirects')->insert(['id' => 1, 'tenant_id' => 1, 'status_code' => 307]);

        $migration->up();

        DB::table('tenants')->insert([['id' => 2, 'default_locale' => null]]);
        DB::table('redirects')->insert([['id' => 2, 'tenant_id' => 2, 'status_code' => null]]);
        // Written past the panel, without a word about either.
        DB::table('tenants')->insert(['id' => 3]);
        DB::table('redirects')->insert(['id' => 3, 'tenant_id' => 3]);

        expect(DB::table('tenants')->pluck('default_locale', 'id')->all())->toBe([1 => 'en', 2 => null, 3 => 'de'])
            ->and(DB::table('redirects')->pluck('status_code', 'id')->all())->toBe([1 => 307, 2 => null, 3 => 302]);

        // What applies by then, not the defaults of the columns.
        app()->setLocale('fr');
        config(['cms.redirects.confirmed_status' => 308]);

        $migration->down();

        expect(DB::table('tenants')->pluck('default_locale', 'id')->all())->toBe([1 => 'en', 2 => 'fr', 3 => 'de'])
            ->and(DB::table('redirects')->pluck('status_code', 'id')->all())->toBe([1 => 307, 2 => 308, 3 => 302])
            ->and(fn () => DB::table('tenants')->insert(['default_locale' => null]))->toThrow(QueryException::class)
            ->and(fn () => DB::table('redirects')->insert(['tenant_id' => 1, 'status_code' => null]))->toThrow(QueryException::class);
    });
});
