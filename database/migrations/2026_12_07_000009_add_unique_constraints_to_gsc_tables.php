<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gsc_page_stats', function (Blueprint $table) {
            $table->unique(['gsc_setting_id', 'date', 'page'], 'gsc_page_stats_uniq');
        });
        Schema::table('gsc_query_stats', function (Blueprint $table) {
            $table->unique(['gsc_setting_id', 'date', 'query'], 'gsc_query_stats_uniq');
        });
        Schema::table('gsc_page_query_stats', function (Blueprint $table) {
            $table->unique(['gsc_setting_id', 'date', 'page', 'query'], 'gsc_pq_stats_uniq');
        });
    }

    public function down(): void
    {
        Schema::table('gsc_page_query_stats', fn ($t) => $t->dropUnique('gsc_pq_stats_uniq'));
        Schema::table('gsc_query_stats',      fn ($t) => $t->dropUnique('gsc_query_stats_uniq'));
        Schema::table('gsc_page_stats',       fn ($t) => $t->dropUnique('gsc_page_stats_uniq'));
    }
};
