<?php

use Illuminate\Database\Schema\Blueprint;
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
