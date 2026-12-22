<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The tenant settings page offered a footer text that no view ever
     * rendered; text for a site's footer is a fragment. Fresh installs create
     * the table without the column, so there this is a no-op.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('tenants', 'footer_text')) {
            return;
        }

        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropColumn('footer_text');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('tenants', 'footer_text')) {
            return;
        }

        Schema::table('tenants', function (Blueprint $table): void {
            $table->text('footer_text')->nullable();
        });
    }
};
