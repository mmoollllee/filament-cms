<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The panel saves both empty where nobody chose anything: the app's locale and
     * `cms.redirects.confirmed_status` apply then, resolved where they are used. Rows written
     * past the panel without either still get the default of the column.
     */
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->string('default_locale')->nullable()->default('de')->change();
        });

        Schema::table('redirects', function (Blueprint $table): void {
            $table->unsignedSmallInteger('status_code')->nullable()->default(302)->change();
        });
    }

    public function down(): void
    {
        DB::table('tenants')->whereNull('default_locale')->update(['default_locale' => app()->getLocale()]);
        // Read from the config, not from the model: this file is the app's and has to roll
        // back with a release of the package that knows no redirect without a status.
        DB::table('redirects')->whereNull('status_code')->update(['status_code' => (int) config('cms.redirects.confirmed_status', 301)]);

        Schema::table('tenants', function (Blueprint $table): void {
            $table->string('default_locale')->default('de')->change();
        });

        Schema::table('redirects', function (Blueprint $table): void {
            $table->unsignedSmallInteger('status_code')->default(302)->change();
        });
    }
};
