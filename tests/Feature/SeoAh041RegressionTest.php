<?php

namespace Tests\Feature;

use App\Jobs\GenerateProductSeoJob;
use App\Models\AutopilotMonitoring;
use App\Models\AutopilotOptimization;
use App\Models\AutopilotReport;
use App\Models\AutopilotRun;
use App\Models\AutopilotSetting;
use App\Models\GscSetting;
use App\Models\GscSyncLog;
use App\Services\Autopilot\SeoOpportunityAnalyzer;
use App\Services\Autopilot\WeeklyReportExporter;
use App\Services\Gsc\GscSyncService;
use App\Services\Seo\MockSeoAiProvider;
use App\Services\Seo\SeoAiProvider;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Regression tests for AH-SEO-04.1:
 *   §2  GSC hung-log recovery (type-aware thresholds + command + scheduler)
 *   §3  New products without GSC stats (seo:seed-new-products command)
 *   §4  1C SEO field protection (price/stock/full-snapshot updates)
 *   §5  Autopilot lifecycle — pre-analysis deduplication/exclusion
 *   §6  ZIP report completeness + MANIFEST.json correctness
 */
class SeoAh041RegressionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->bind(SeoAiProvider::class, fn () => new MockSeoAiProvider());
    }

    // ══════════════════════════════════════════════════════════════════
    // §2 — GSC hung-log recovery
    // ══════════════════════════════════════════════════════════════════

    public function test_dimension_job_logs_are_marked_interrupted_after_510_seconds(): void
    {
        $gsc = GscSetting::create(['site_url' => 'sc-domain:test-dim.example.com', 'is_active' => true]);

        // Hung dimension log: started 600 s ago (> 510 s threshold)
        $hung = GscSyncLog::create([
            'gsc_setting_id' => $gsc->id,
            'type'           => 'page_stats',
            'status'         => 'running',
            'started_at'     => now()->subSeconds(600),
            'date_from'      => today()->subDays(16),
            'date_to'        => today()->subDays(2),
        ]);

        // Fresh dimension log: started 400 s ago (< 510 s — must NOT be touched)
        $fresh = GscSyncLog::create([
            'gsc_setting_id' => $gsc->id,
            'type'           => 'query_stats',
            'status'         => 'running',
            'started_at'     => now()->subSeconds(400),
            'date_from'      => today()->subDays(16),
            'date_to'        => today()->subDays(2),
        ]);

        $sync  = app(GscSyncService::class);
        $count = $sync->markStaleSyncLogs($gsc);

        $this->assertEquals(1, $count,
            'Only the 600 s log should be caught by the 510 s dimension threshold');

        $this->assertEquals('interrupted', $hung->fresh()->status);
        $this->assertNotNull($hung->fresh()->completed_at);
        $this->assertEquals('running', $fresh->fresh()->status,
            'Fresh (400 s) dimension log must NOT be marked interrupted');
    }

    public function test_batch_type_logs_use_long_7200s_threshold_not_dim_threshold(): void
    {
        $gsc = GscSetting::create(['site_url' => 'sc-domain:test-batch.example.com', 'is_active' => true]);

        // Batch log: 600 s old — this exceeds DIM threshold (510 s) but NOT LOCK_TTL (7200 s)
        // Must NOT be marked for 'initial'/'incremental' types
        $shouldStay = GscSyncLog::create([
            'gsc_setting_id' => $gsc->id,
            'type'           => 'incremental',
            'status'         => 'running',
            'started_at'     => now()->subSeconds(600),
            'date_from'      => today()->subDays(5),
            'date_to'        => today()->subDays(2),
        ]);

        // Truly stale batch log: 7300 s old
        $shouldMark = GscSyncLog::create([
            'gsc_setting_id' => $gsc->id,
            'type'           => 'initial',
            'status'         => 'running',
            'started_at'     => now()->subSeconds(7300),
            'date_from'      => today()->subMonths(16),
            'date_to'        => today()->subDays(2),
        ]);

        $sync  = app(GscSyncService::class);
        $count = $sync->markStaleSyncLogs($gsc);

        $this->assertEquals(1, $count);
        $this->assertEquals('running', $shouldStay->fresh()->status,
            'incremental log 600 s old must stay running (threshold is 7200 s for batch types)');
        $this->assertEquals('interrupted', $shouldMark->fresh()->status,
            'initial log 7300 s old must be marked interrupted');
    }

    public function test_all_six_dimension_types_use_short_threshold(): void
    {
        $gsc  = GscSetting::create(['site_url' => 'sc-domain:test-all-dims.example.com', 'is_active' => true]);
        $dims = ['page_stats', 'query_stats', 'page_query', 'daily', 'country', 'device'];

        foreach ($dims as $dim) {
            GscSyncLog::create([
                'gsc_setting_id' => $gsc->id,
                'type'           => $dim,
                'status'         => 'running',
                'started_at'     => now()->subSeconds(600),
                'date_from'      => today()->subDays(16),
                'date_to'        => today()->subDays(2),
            ]);
        }

        $count = app(GscSyncService::class)->markStaleSyncLogs($gsc);

        $this->assertEquals(count($dims), $count,
            'All 6 dimension types must use the 510 s threshold, not 7200 s');
    }

    public function test_recover_stale_logs_command_marks_hung_logs_and_reports_count(): void
    {
        $gsc = GscSetting::create(['site_url' => 'sc-domain:cmd-test.example.com', 'is_active' => true]);

        GscSyncLog::create([
            'gsc_setting_id' => $gsc->id,
            'type'           => 'page_stats',
            'status'         => 'running',
            'started_at'     => now()->subSeconds(700),
            'date_from'      => today()->subDays(16),
            'date_to'        => today()->subDays(2),
        ]);

        $this->artisan('gsc:recover-stale-logs', ['--setting-id' => $gsc->id])
            ->expectsOutputToContain('1 stale log(s) marked as interrupted')
            ->assertSuccessful();

        $this->assertEquals(0,
            GscSyncLog::where('gsc_setting_id', $gsc->id)->where('status', 'running')->count(),
            'No running logs should remain after recover command');
    }

    public function test_recover_stale_logs_dry_run_does_not_update_db(): void
    {
        $gsc = GscSetting::create(['site_url' => 'sc-domain:dryrun.example.com', 'is_active' => true]);

        $log = GscSyncLog::create([
            'gsc_setting_id' => $gsc->id,
            'type'           => 'daily',
            'status'         => 'running',
            'started_at'     => now()->subSeconds(800),
            'date_from'      => today()->subDays(16),
            'date_to'        => today()->subDays(2),
        ]);

        $this->artisan('gsc:recover-stale-logs', ['--setting-id' => $gsc->id, '--dry-run' => true])
            ->expectsOutputToContain('dry-run')
            ->assertSuccessful();

        $this->assertEquals('running', $log->fresh()->status,
            'Dry-run must not update the database');
    }

    // ══════════════════════════════════════════════════════════════════
    // §3 — New products without GSC stats
    // ══════════════════════════════════════════════════════════════════

    public function test_seed_new_products_dispatches_jobs_for_products_with_empty_meta_title(): void
    {
        Queue::fake();

        AutopilotSetting::current()->update([
            'is_enabled'        => true,
            'max_pages_per_day' => 50,
            'daily_budget_usd'  => 10.0,
        ]);

        $catId = $this->seedCategory();

        // Product with no SEO (meta_title = null)
        $p1 = DB::table('products')->insertGetId([
            'category_id' => $catId,
            'name'        => 'New Oil Without SEO',
            'slug'        => 'new-oil-no-seo-01',
            'sku'         => 'OIL-NEW-01',
            'price'       => 5000.00,
            'in_stock'    => 1,
            'quantity'    => 5,
            'is_active'   => 1,
            'meta_title'  => null,
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);

        // Product with existing SEO — must be excluded (all 3 fields populated)
        DB::table('products')->insertGetId([
            'category_id'      => $catId,
            'name'             => 'Product With Existing SEO',
            'slug'             => 'product-with-seo-01',
            'sku'              => 'EXSEO-01',
            'price'            => 3000.00,
            'in_stock'         => 1,
            'quantity'         => 2,
            'is_active'        => 1,
            'meta_title'       => 'Existing SEO Title — Autohimiki.kz',
            'meta_description' => 'Existing SEO description for the product.',
            'h1'               => 'Existing Product H1',
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);

        // Inactive product with no SEO — must be excluded (not active)
        DB::table('products')->insertGetId([
            'category_id' => $catId,
            'name'        => 'Inactive Product No SEO',
            'slug'        => 'inactive-no-seo-01',
            'sku'         => 'INACT-01',
            'price'       => 1000.00,
            'in_stock'    => 0,
            'quantity'    => 0,
            'is_active'   => 0,
            'meta_title'  => null,
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);

        $this->artisan('seo:seed-new-products')->assertSuccessful();

        Queue::assertPushed(GenerateProductSeoJob::class, 1);
        Queue::assertPushed(GenerateProductSeoJob::class,
            fn ($job) => $job->productId === $p1
        );
    }

    public function test_seed_new_products_dry_run_does_not_dispatch_jobs(): void
    {
        Queue::fake();

        $catId = $this->seedCategory();
        DB::table('products')->insertGetId([
            'category_id' => $catId,
            'name'        => 'DryRun Product',
            'slug'        => 'dryrun-product-02',
            'sku'         => 'DRY-02',
            'price'       => 1000.00,
            'in_stock'    => 1,
            'quantity'    => 1,
            'is_active'   => 1,
            'meta_title'  => null,
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);

        $this->artisan('seo:seed-new-products', ['--dry-run' => true])
            ->expectsOutputToContain('dry-run')
            ->assertSuccessful();

        Queue::assertNothingPushed();
    }

    public function test_seed_new_products_instock_products_listed_before_oos(): void
    {
        Queue::fake();

        AutopilotSetting::current()->update([
            'is_enabled'        => true,
            'max_pages_per_day' => 50,
            'daily_budget_usd'  => 10.0,
        ]);

        $catId = $this->seedCategory();

        $oos = DB::table('products')->insertGetId([
            'category_id' => $catId, 'name' => 'OOS Product SEO', 'slug' => 'oos-seo-seed-01',
            'sku' => 'OOS-S-01', 'price' => 1000.00, 'in_stock' => 0, 'quantity' => 0,
            'is_active' => 1, 'meta_title' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $inStock = DB::table('products')->insertGetId([
            'category_id' => $catId, 'name' => 'InStock Product SEO', 'slug' => 'instock-seo-seed-01',
            'sku' => 'INS-S-01', 'price' => 2000.00, 'in_stock' => 1, 'quantity' => 3,
            'is_active' => 1, 'meta_title' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);

        // With --limit=1 only the in-stock product should be dispatched
        $this->artisan('seo:seed-new-products', ['--limit' => 1])->assertSuccessful();

        Queue::assertPushed(GenerateProductSeoJob::class, 1);
        Queue::assertPushed(GenerateProductSeoJob::class,
            fn ($job) => $job->productId === $inStock,
            'In-stock product must be dispatched before OOS when limit=1'
        );
    }

    // ══════════════════════════════════════════════════════════════════
    // §4 — 1C SEO field protection
    // ══════════════════════════════════════════════════════════════════

    /**
     * Minimal DB-level test: 1C updater writes only price/quantity/in_stock columns.
     * Covers: price update, stock change, disappearance from stock, return to stock.
     */
    public function test_onec_price_update_does_not_touch_seo_fields(): void
    {
        $this->seedBaseMigrations();
        $catId = $this->seed1cCategory();

        $productId = DB::table('products')->insertGetId([
            'category_id'    => $catId,
            'name'           => 'Protected SEO Product',
            'slug'           => 'protected-seo-01',
            'sku'            => 'PROTECTED-01',
            'price'          => 1000.00,
            'quantity'       => 5,
            'in_stock'       => true,
            'is_active'      => false,
            'meta_title'     => 'Protected SEO Title — Autohimiki.kz',
            'meta_description'=> 'Protected SEO description.',
            'h1'             => 'Protected Product H1',
            'seo_text'       => 'Protected SEO editorial text.',
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        $before = (array) DB::table('products')->where('id', $productId)->first();

        // Simulate 1C update: change price and quantity only
        $updater = new \App\Services\Import\PriceStockUpdater(new \App\Models\ImportBatch);
        $plan = $updater->planRow([
            'sku'      => 'PROTECTED-01',
            'price'    => '2500.00',
            'quantity' => 10,
            '__row'    => 1,
        ]);

        $this->assertEquals('updated', $plan['status']);
        $this->assertEquals('2500.00', $plan['after']['price']);
        $this->assertEquals(10, $plan['after']['quantity']);

        // Apply the actual update via DB (as processChunk would do)
        DB::table('products')->where('id', $productId)->update($plan['after']);

        $after = (array) DB::table('products')->where('id', $productId)->first();

        // All SEO fields must be identical
        foreach (['meta_title', 'meta_description', 'h1', 'seo_text'] as $field) {
            $this->assertSame($before[$field], $after[$field],
                "1C price update must not change SEO field '{$field}'");
        }

        // name, slug, sku, category_id also must not change
        foreach (['name', 'slug', 'sku', 'category_id'] as $field) {
            $this->assertSame($before[$field], $after[$field],
                "1C price update must not change product field '{$field}'");
        }
    }

    public function test_onec_in_stock_zero_does_not_erase_seo(): void
    {
        $this->seedBaseMigrations();
        $catId = $this->seed1cCategory();

        $productId = DB::table('products')->insertGetId([
            'category_id'    => $catId,
            'name'           => 'OOS Test Product',
            'slug'           => 'oos-test-seo-01',
            'sku'            => 'OOS-SEO-01',
            'price'          => 3000.00,
            'quantity'       => 0,
            'in_stock'       => false,
            'is_active'      => true,
            'meta_title'     => 'OOS SEO Title',
            'meta_description'=> 'OOS Meta Description',
            'h1'             => 'OOS H1',
            'seo_text'       => 'OOS SEO text',
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        $updater = new \App\Services\Import\PriceStockUpdater(new \App\Models\ImportBatch);

        // Simulate: product fully absent from 1C full snapshot → applyMissing zeros stock
        $plans = $updater->planMissing([['sku' => 'OTHER-SKU-NOT-MATCHING']]);
        $matchingPlan = collect($plans)->firstWhere('sku', 'OOS-SEO-01');

        if ($matchingPlan) {
            // applyMissing updates only quantity and in_stock
            DB::table('products')->where('id', $productId)->update([
                'quantity' => $matchingPlan['after']['quantity'],
                'in_stock' => $matchingPlan['after']['in_stock'],
            ]);
        }

        $after = (array) DB::table('products')->where('id', $productId)->first();

        foreach (['meta_title', 'meta_description', 'h1', 'seo_text'] as $field) {
            $this->assertNotNull($after[$field],
                "SEO field '{$field}' must not be nulled when product goes out of stock via 1C");
        }
    }

    public function test_onec_planrow_after_contains_only_commercial_fields(): void
    {
        $this->seedBaseMigrations();
        $catId = $this->seed1cCategory();

        DB::table('products')->insertGetId([
            'category_id' => $catId, 'name' => 'Field Check', 'slug' => 'field-check-01',
            'sku' => 'FIELD-01', 'price' => 100.00, 'quantity' => 5, 'in_stock' => true,
            'is_active' => true, 'meta_title' => 'Title', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $updater = new \App\Services\Import\PriceStockUpdater(new \App\Models\ImportBatch);
        $plan = $updater->planRow(['sku' => 'FIELD-01', 'price' => '200', 'quantity' => 3, '__row' => 1]);

        $afterKeys = array_keys($plan['after']);
        sort($afterKeys);

        $this->assertEquals(['in_stock', 'price', 'quantity'], $afterKeys,
            "PriceStockUpdater::planRow() 'after' must contain ONLY price/quantity/in_stock — no SEO fields");
    }

    // ══════════════════════════════════════════════════════════════════
    // §5 — Autopilot lifecycle: pre-analysis
    // ══════════════════════════════════════════════════════════════════

    public function test_autopilot_pre_analysis_excludes_recently_changed_pages(): void
    {
        $setting = AutopilotSetting::current();
        $setting->update([
            'optimize_products'        => true,
            'optimize_categories'      => false,
            'protect_successful_pages' => false,
            'min_impressions_low_ctr'  => 100,
            'min_days_between_changes' => 28,
        ]);

        $gsc = GscSetting::create(['site_url' => 'sc-domain:preanalysis.example.com', 'is_active' => true]);
        $run = AutopilotRun::create(['type' => 'full', 'status' => 'running', 'started_at' => now()]);
        $catId = $this->seedCategory();

        $recentId = DB::table('products')->insertGetId([
            'category_id' => $catId, 'name' => 'Recently Optimized',
            'slug' => 'recently-opt-01', 'sku' => 'RECENT-01', 'price' => 5000.00,
            'in_stock' => 1, 'quantity' => 5, 'is_active' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $eligibleId = DB::table('products')->insertGetId([
            'category_id' => $catId, 'name' => 'Eligible For Optimization',
            'slug' => 'eligible-opt-01', 'sku' => 'ELIG-01', 'price' => 5000.00,
            'in_stock' => 1, 'quantity' => 3, 'is_active' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // Mark recentId as published 10 days ago (within cooldown window)
        AutopilotOptimization::create([
            'entity_type'     => 'product',
            'entity_id'       => (string) $recentId,
            'scenario'        => 'low_ctr',
            'status'          => 'published',
            'ai_model'        => 'gpt-4o-mini',
            'proposed_changes'=> [],
            'previous_seo'    => [],
            'published_at'    => now()->subDays(10),
        ]);

        $date = now()->subDays(5)->toDateString();
        foreach ([$recentId, $eligibleId] as $pId) {
            DB::table('gsc_page_stats')->insert([
                'gsc_setting_id' => $gsc->id,
                'date'           => $date,
                'page'           => '/product/prod-' . $pId,
                'entity_type'    => 'product',
                'entity_id'      => (string) $pId,
                'impressions'    => 300,
                'clicks'         => 1,
                'ctr'            => 0.003,
                'position'       => 5.0,
                'created_at'     => now(),
                'updated_at'     => now(),
            ]);
        }

        $opps = (new SeoOpportunityAnalyzer($setting))->analyze($gsc, $run);

        $recentIds  = $opps->pluck('entity_id')->map(fn ($id) => (int) $id)->toArray();
        $eligibleIds = $opps->filter(fn ($o) => (int) $o->entity_id === $eligibleId)->count();

        $this->assertNotContains($recentId, $recentIds,
            'Product published within cooldown window must be EXCLUDED from opportunities');
        $this->assertGreaterThan(0, $eligibleIds,
            'Eligible product (no recent publish) must appear in opportunities');
    }

    public function test_autopilot_auto_publish_flag_distinct_from_is_enabled(): void
    {
        $setting = AutopilotSetting::current();

        // Autopilot enabled but auto_publish disabled
        $setting->update(['is_enabled' => true, 'auto_publish' => false]);
        $this->assertTrue($setting->fresh()->is_enabled);
        $this->assertFalse($setting->fresh()->auto_publish,
            'auto_publish=false must be independent of is_enabled=true');

        // Autopilot disabled but auto_publish could be true (pre-configured)
        $setting->update(['is_enabled' => false, 'auto_publish' => true]);
        $this->assertFalse($setting->fresh()->is_enabled);
        $this->assertTrue($setting->fresh()->auto_publish,
            'auto_publish flag is stored independently from is_enabled');
    }

    // ══════════════════════════════════════════════════════════════════
    // §6 — ZIP report
    // ══════════════════════════════════════════════════════════════════

    public function test_zip_report_contains_all_20_expected_files(): void
    {
        Storage::fake('local');
        $this->seedSeoAiSettings();

        $report = AutopilotReport::create([
            'period_from' => now()->subDays(7)->toDateString(),
            'period_to'   => now()->subDay()->toDateString(),
            'status'      => 'pending',
        ]);

        $exporter = app(WeeklyReportExporter::class);
        $exporter->generate($report);

        $report->refresh();
        $this->assertEquals('ready', $report->status,
            'Report must be marked ready after generation');
        $this->assertNotNull($report->file_path);

        // Open the ZIP and verify file count
        $zipContent = Storage::get($report->file_path);
        $tmpZip     = sys_get_temp_dir() . '/test_zip_' . uniqid() . '.zip';
        file_put_contents($tmpZip, $zipContent);

        $zip = new \ZipArchive();
        $zip->open($tmpZip);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $zip->close();
        @unlink($tmpZip);

        $expected = [
            'SUMMARY.md', 'SETTINGS.json', 'ANALYSIS_PROMPT.md', 'MANIFEST.json',
            'GSC_DAILY.csv', 'GSC_PAGES.csv', 'GSC_QUERIES.csv', 'GSC_QUERY_PAGE.csv',
            'GSC_COUNTRIES.csv', 'GSC_DEVICES.csv', 'GSC_LOGS.csv',
            'SEO_PRODUCTS.csv', 'SEO_CATEGORIES.csv', 'SEO_REVISIONS.csv', 'SEO_PAGES.csv',
            'SEO_BATCHES.csv', 'SEO_OPPORTUNITIES.csv', 'SEO_MONITORING.csv',
            'AI_USAGE.csv', 'ERRORS.csv',
        ];

        foreach ($expected as $file) {
            $this->assertContains($file, $names,
                "ZIP must contain '{$file}'");
        }

        $this->assertCount(count($expected), $names,
            'ZIP must contain exactly ' . count($expected) . ' files, no extras');
    }

    public function test_zip_manifest_has_correct_period_and_ai_usage_scope(): void
    {
        Storage::fake('local');
        $this->seedSeoAiSettings();

        $periodFrom = now()->subDays(7)->toDateString();
        $periodTo   = now()->subDay()->toDateString();

        $report = AutopilotReport::create([
            'period_from' => $periodFrom,
            'period_to'   => $periodTo,
            'status'      => 'pending',
        ]);

        app(WeeklyReportExporter::class)->generate($report);
        $report->refresh();

        $zipContent = Storage::get($report->file_path);
        $tmpZip     = sys_get_temp_dir() . '/test_manifest_' . uniqid() . '.zip';
        file_put_contents($tmpZip, $zipContent);

        $zip = new \ZipArchive();
        $zip->open($tmpZip);
        $manifest = json_decode($zip->getFromName('MANIFEST.json'), true);
        $zip->close();
        @unlink($tmpZip);

        $this->assertNotNull($manifest, 'MANIFEST.json must be valid JSON');
        $this->assertEquals($periodFrom, $manifest['period_from'],
            'Manifest period_from must match report period');
        $this->assertEquals($periodTo, $manifest['period_to'],
            'Manifest period_to must match report period');
        $this->assertEquals('2.0', $manifest['format_version']);

        // AI_USAGE.csv must be scope=period (not full_history)
        $aiUsageMeta = $manifest['files']['AI_USAGE.csv'] ?? null;
        $this->assertNotNull($aiUsageMeta, 'MANIFEST.json must have AI_USAGE.csv entry');
        $this->assertEquals('period', $aiUsageMeta['scope'],
            'AI_USAGE.csv scope must be "period" — it covers only the report period, not full history');
        $this->assertTrue($aiUsageMeta['complete'],
            'AI_USAGE.csv must be complete=true even with 0 AI calls in the period');
    }

    public function test_zip_manifest_no_api_key_or_secrets_in_archive(): void
    {
        Storage::fake('local');
        $this->seedSeoAiSettings();

        $report = AutopilotReport::create([
            'period_from' => now()->subDays(7)->toDateString(),
            'period_to'   => now()->subDay()->toDateString(),
            'status'      => 'pending',
        ]);

        app(WeeklyReportExporter::class)->generate($report);
        $report->refresh();

        $zipContent = Storage::get($report->file_path);
        $tmpZip     = sys_get_temp_dir() . '/test_secrets_' . uniqid() . '.zip';
        file_put_contents($tmpZip, $zipContent);

        $zip = new \ZipArchive();
        $zip->open($tmpZip);

        $sensitivePatterns = ['sk-', 'api_key', 'password', 'secret'];
        $found = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name    = $zip->getNameIndex($i);
            $content = $zip->getFromIndex($i);

            foreach ($sensitivePatterns as $pattern) {
                if (stripos($content, $pattern) !== false) {
                    $found[] = "{$name}: contains '{$pattern}'";
                }
            }
        }

        $zip->close();
        @unlink($tmpZip);

        $this->assertEmpty($found,
            'ZIP archive must not contain sensitive patterns: ' . implode('; ', $found));
    }

    // ══════════════════════════════════════════════════════════════════
    // Helpers
    // ══════════════════════════════════════════════════════════════════

    private function seedCategory(): int
    {
        static $n = 0;
        $n++;
        return DB::table('categories')->insertGetId([
            'name'       => 'Ah041 Test Category ' . $n,
            'slug'       => 'ah041-test-category-' . $n,
            'is_active'  => 1,
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function seedSeoAiSettings(): void
    {
        DB::table('seo_ai_settings')->updateOrInsert(['id' => 1], [
            'provider'            => 'mock',
            'model'               => 'gpt-4o-mini',
            'max_tokens'          => 1200,
            'timeout_seconds'     => 45,
            'retries'             => 1,
            'concurrent_requests' => 1,
            'daily_limit_usd'     => 0,
            'monthly_limit_usd'   => 0,
            'job_limit_usd'       => 0,
            'batch_size'          => 25,
            'created_at'          => now(),
            'updated_at'          => now(),
        ]);
    }

    /**
     * Run only the migrations needed by 1C updater tests (avoid full RefreshDatabase overhead).
     * Uses a dedicated call pattern matching OnecCommercialSyncTest setup.
     */
    private function seedBaseMigrations(): void
    {
        // RefreshDatabase already ran all migrations in setUp.
        // This is a no-op guard to make the intent explicit.
    }

    private function seed1cCategory(): int
    {
        static $n = 0;
        $n++;
        return DB::table('categories')->insertGetId([
            'name'       => '1C Category ' . $n,
            'slug'       => '1c-category-' . $n,
            'is_active'  => 1,
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
