<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tracks the origin of each SEO draft so automatic and manual
 * generations can be distinguished for budget accounting, deduplication,
 * and publish-policy enforcement.
 *
 * Values: 'manual' | 'auto' (seo:seed-new-products) | 'autopilot'
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seo_drafts', function (Blueprint $table) {
            $table->string('source', 20)->nullable()->after('ai_generated');
        });
    }

    public function down(): void
    {
        Schema::table('seo_drafts', function (Blueprint $table) {
            $table->dropColumn('source');
        });
    }
};
