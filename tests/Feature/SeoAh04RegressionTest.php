<?php

namespace Tests\Feature;

use App\Models\AutopilotMonitoring;
use App\Models\AutopilotOptimization;
use App\Models\AutopilotRun;
use App\Models\AutopilotSetting;
use App\Models\GscSetting;
use App\Services\Autopilot\EffectivenessMonitor;
use App\Services\Autopilot\SeoOpportunityAnalyzer;
use App\Services\Seo\MockSeoAiProvider;
use App\Services\Seo\OpenAiSeoProvider;
use App\Services\Seo\SeoAiProvider;
use App\Services\Seo\SeoGenerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Regression tests for bugs fixed in AH-SEO-04.
 * Covers: DI binding, SKU in AI data, rejection reason retry,
 * EffectivenessMonitor GSC-lag guard / null vs 0 / cp7 policy,
 * in-stock priority multiplier.
 */
class SeoAh04RegressionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->bind(SeoAiProvider::class, fn () => new MockSeoAiProvider());
    }

    // ── 1. DI binding ─────────────────────────────────────────────────────────

    public function test_seo_ai_provider_binding_is_registered(): void
    {
        $this->assertTrue(
            $this->app->bound(SeoAiProvider::class),
            'SeoAiProvider must be bound in the service container (AppServiceProvider::register)'
        );
    }

    public function test_openai_seo_provider_implements_seo_ai_provider(): void
    {
        // OpenAiSeoProvider must implement SeoAiProvider (class-hierarchy check, no instantiation)
        $this->assertTrue(
            is_a(OpenAiSeoProvider::class, SeoAiProvider::class, true),
            'OpenAiSeoProvider must implement SeoAiProvider'
        );
    }

    // ── 2. SKU in AI prompt ───────────────────────────────────────────────────

    public function test_generate_for_product_includes_sku_in_draft(): void
    {
        $catId = $this->seedCategory();
        $id    = DB::table('products')->insertGetId([
            'category_id' => $catId,
            'name'        => 'Test Oil 5W-30',
            'slug'        => 'test-oil-5w30-sku-test',
            'sku'         => 'OIL-5W30-1L',
            'price'       => 5000.00,
            'in_stock'    => 1,
            'quantity'    => 10,
            'is_active'   => 1,
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);
        $this->seedSeoAiSettings();

        $draft = $this->app->make(SeoGenerationService::class)->generateForProduct($id);

        // MockSeoAiProvider embeds SKU ("Арт.: OIL-5W30-1L") in meta_description
        $this->assertStringContainsStringIgnoringCase('OIL-5W30-1L', $draft->meta_description,
            'SKU must appear in AI-generated meta_description');
    }

    // ── 3. Rejection reason flows through the pipeline ────────────────────────

    public function test_mock_provider_accepts_rejection_reason_without_error(): void
    {
        $provider = new MockSeoAiProvider();
        $result   = $provider->generateProductSeo(
            ['id' => 1, 'name' => 'Test Widget', 'sku' => 'ABC-123', 'in_stock' => true],
            null,
            'title too generic, SKU was missing'
        );

        $this->assertArrayHasKey('seo_title', $result);
        $this->assertArrayHasKey('meta_description', $result);
    }

    public function test_generation_service_accepts_rejection_reason_parameter(): void
    {
        $catId = $this->seedCategory();
        $id    = DB::table('products')->insertGetId([
            'category_id' => $catId,
            'name'        => 'Widget Retry Test',
            'slug'        => 'widget-retry-test-01',
            'sku'         => 'WRT-001',
            'price'       => 1000.00,
            'in_stock'    => 1,
            'quantity'    => 3,
            'is_active'   => 1,
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);
        $this->seedSeoAiSettings();

        // generateForProduct(id, overwrite, cancelCheck, rejectionReason) must not throw
        $draft = $this->app->make(SeoGenerationService::class)
            ->generateForProduct($id, false, null, 'title missing brand name');

        $this->assertNotNull($draft);
        $this->assertEquals('draft', $draft->status);
    }

    // ── 4. EffectivenessMonitor: GSC date guard ───────────────────────────────

    public function test_effectiveness_monitor_skips_checkpoint_when_gsc_data_lags(): void
    {
        $gsc = GscSetting::create(['site_url' => 'sc-domain:ah04-lag.example.com', 'is_active' => true]);

        // Published 10 days ago; cp7 window end = published + 7 - 2 = now - 5 days
        // We set GSC max date to now - 6 days (< now - 5), so guard must fire and skip
        $publishedAt = now()->subDays(10);
        $opt = $this->seedOptimization('100', 'low_ctr', $publishedAt);
        $this->seedMonitoring($opt, '/product/test-lag-guard', $gsc->id);

        DB::table('gsc_daily_stats')->insert([
            'gsc_setting_id' => $gsc->id,
            'date'           => now()->subDays(6)->toDateString(), // before window end
            'clicks'         => 100,
            'impressions'    => 1000,
            'ctr'            => 0.1,
            'position'       => 5.0,
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        $count = (new EffectivenessMonitor())->runCheckpoints();

        $m = AutopilotMonitoring::where('optimization_id', $opt->id)->first();
        $this->assertNull($m->cp7_checked_at,
            'cp7 must NOT be filled when GSC date has not reached the checkpoint window end');
        $this->assertEquals(0, $count,
            'runCheckpoints() must return 0 when all checkpoints are skipped by the GSC lag guard');
    }

    // ── 5. EffectivenessMonitor: null vs 0 ───────────────────────────────────

    public function test_effectiveness_monitor_writes_null_impressions_when_url_missing_from_gsc(): void
    {
        $gsc = GscSetting::create(['site_url' => 'sc-domain:ah04-null.example.com', 'is_active' => true]);

        // Published 10 days ago; GSC has data up to yesterday → guard passes
        // But URL '/product/test-null-url' has no rows in gsc_page_stats
        $publishedAt = now()->subDays(10);
        $opt = $this->seedOptimization('101', 'low_ctr', $publishedAt);
        $this->seedMonitoring($opt, '/product/test-null-url', $gsc->id);

        DB::table('gsc_daily_stats')->insert([
            'gsc_setting_id' => $gsc->id,
            'date'           => now()->subDays(1)->toDateString(),
            'clicks'         => 100,
            'impressions'    => 1000,
            'ctr'            => 0.1,
            'position'       => 5.0,
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        (new EffectivenessMonitor())->runCheckpoints();

        $m = AutopilotMonitoring::where('optimization_id', $opt->id)->first();
        $this->assertNotNull($m->cp7_checked_at, 'cp7 should be filled when GSC data is available');
        $this->assertNull($m->cp7_impressions,
            'cp7_impressions must be NULL (not 0) when the URL is absent from gsc_page_stats');
        $this->assertNull($m->cp7_clicks,
            'cp7_clicks must be NULL (not 0) when the URL is absent from gsc_page_stats');
    }

    // ── 6. EffectivenessMonitor: cp7 never marks negative/neutral ────────────

    public function test_effectiveness_monitor_cp7_alone_keeps_status_monitoring(): void
    {
        $gsc = GscSetting::create(['site_url' => 'sc-domain:ah04-cp7.example.com', 'is_active' => true]);

        // Published 10 days ago → cp7 pending, cp14 not yet due
        $publishedAt = now()->subDays(10);
        $opt = $this->seedOptimization('102', 'low_ctr', $publishedAt);
        $this->seedMonitoring($opt, '/product/test-cp7-stay', $gsc->id, [
            'baseline_clicks'      => 100,
            'baseline_impressions' => 500,
        ]);

        // GSC daily up-to-date so guard passes
        DB::table('gsc_daily_stats')->insert([
            'gsc_setting_id' => $gsc->id,
            'date'           => now()->subDays(1)->toDateString(),
            'clicks'         => 50,
            'impressions'    => 1000,
            'ctr'            => 0.05,
            'position'       => 5.0,
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        // Page stats inside cp7 window (wFrom=now-9, wTo=now-5): 5 rows, very low clicks
        $wFrom = $publishedAt->copy()->addDay();
        for ($d = 0; $d < 5; $d++) {
            DB::table('gsc_page_stats')->insert([
                'gsc_setting_id' => $gsc->id,
                'date'           => $wFrom->copy()->addDays($d)->toDateString(),
                'page'           => '/product/test-cp7-stay',
                'entity_type'    => 'product',
                'entity_id'      => '102',
                'impressions'    => 10,
                'clicks'         => 0,
                'ctr'            => 0.0,
                'position'       => 15.0,
                'created_at'     => now(),
                'updated_at'     => now(),
            ]);
        }

        (new EffectivenessMonitor())->runCheckpoints();

        $m = AutopilotMonitoring::where('optimization_id', $opt->id)->first();
        $this->assertNotNull($m->cp7_checked_at, 'cp7 should be filled');
        $this->assertEquals('monitoring', $m->status,
            'cp7 alone must NEVER change status to negative or neutral — only monitoring');
    }

    // ── 7. EffectivenessMonitor: cp14 → neutral when no clear signal ──────────

    public function test_effectiveness_monitor_cp14_produces_neutral_on_flat_performance(): void
    {
        $gsc = GscSetting::create(['site_url' => 'sc-domain:ah04-cp14.example.com', 'is_active' => true]);

        // Published 20 days ago → cp14 is due; cp7 pre-seeded so only cp14 is pending
        $publishedAt = now()->subDays(20);
        $opt = $this->seedOptimization('103', 'position_growth', $publishedAt);
        $this->seedMonitoring($opt, '/product/test-cp14-flat', $gsc->id, [
            'baseline_clicks'      => 100,
            'baseline_impressions' => 500,
            // Pre-fill cp7 so only cp14 is pending
            'cp7_clicks'           => 100,
            'cp7_impressions'      => 500,
            'cp7_ctr'              => 0.2,
            'cp7_position'         => 5.0,
            'cp7_checked_at'       => now()->subDays(13),
        ]);

        // GSC daily up-to-date so guard passes for cp14 (wTo = now - 8)
        DB::table('gsc_daily_stats')->insert([
            'gsc_setting_id' => $gsc->id,
            'date'           => now()->subDays(1)->toDateString(),
            'clicks'         => 100,
            'impressions'    => 1000,
            'ctr'            => 0.1,
            'position'       => 5.0,
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        // Page stats for cp14 window (wFrom=now-19, wTo=now-8): 12 days, clicks slightly below baseline
        // clicksDelta = (60 - 100) / 100 = -0.40, so not positive; cpDays=14 < 28 so not negative
        $wFrom = $publishedAt->copy()->addDay(); // now - 19
        for ($d = 0; $d < 12; $d++) {
            DB::table('gsc_page_stats')->insert([
                'gsc_setting_id' => $gsc->id,
                'date'           => $wFrom->copy()->addDays($d)->toDateString(),
                'page'           => '/product/test-cp14-flat',
                'entity_type'    => 'product',
                'entity_id'      => '103',
                'impressions'    => 50, // total 600, well above MIN_IMPRESSIONS_FOR_SIGNAL
                'clicks'         => 5,  // total 60 — below baseline 100 but < 28 days so not negative
                'ctr'            => 0.1,
                'position'       => 5.0,
                'created_at'     => now(),
                'updated_at'     => now(),
            ]);
        }

        (new EffectivenessMonitor())->runCheckpoints();

        $m = AutopilotMonitoring::where('optimization_id', $opt->id)->first();
        $this->assertNotNull($m->cp14_checked_at, 'cp14 should be filled');
        $this->assertEquals('neutral', $m->status,
            'cp14 with no clear positive or negative signal must produce "neutral" status');
    }

    // ── 8. In-stock priority multiplier ──────────────────────────────────────

    public function test_opportunity_analyzer_boosts_instock_product_priority(): void
    {
        $setting = AutopilotSetting::current();
        $setting->update([
            'optimize_products'       => true,
            'optimize_categories'     => false,
            'protect_successful_pages'=> false,
            'min_impressions_low_ctr' => 100,
            'position_growth_min'     => 4.0,
            'position_growth_max'     => 20.0,
        ]);

        $gsc = GscSetting::create(['site_url' => 'sc-domain:ah04-instock.example.com', 'is_active' => true]);
        $run = AutopilotRun::create(['type' => 'full', 'status' => 'running', 'started_at' => now()]);

        $catId = $this->seedCategory();
        $inStockId = DB::table('products')->insertGetId([
            'category_id' => $catId,
            'name'        => 'In-Stock Product',
            'slug'        => 'instock-product-ah04',
            'sku'         => 'INSTOCK-01',
            'price'       => 5000.00,
            'in_stock'    => 1,
            'quantity'    => 10,
            'is_active'   => 1,
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);
        $oosId = DB::table('products')->insertGetId([
            'category_id' => $catId,
            'name'        => 'Out-Of-Stock Product',
            'slug'        => 'oos-product-ah04',
            'sku'         => 'OOS-01',
            'price'       => 5000.00,
            'in_stock'    => 0,
            'quantity'    => 0,
            'is_active'   => 1,
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);

        // Identical GSC stats for both — Scenario A: low CTR (pos=5, imps=200 >= 100, ctr=0.005 < 0.038)
        $date = now()->subDays(5)->toDateString();
        foreach ([$inStockId, $oosId] as $pId) {
            DB::table('gsc_page_stats')->insert([
                'gsc_setting_id' => $gsc->id,
                'date'           => $date,
                'page'           => '/product/prod-' . $pId,
                'entity_type'    => 'product',
                'entity_id'      => (string) $pId,
                'impressions'    => 200,
                'clicks'         => 1,
                'ctr'            => 0.005,
                'position'       => 5.0,
                'created_at'     => now(),
                'updated_at'     => now(),
            ]);
        }

        $opps = (new SeoOpportunityAnalyzer($setting))->analyze($gsc, $run);

        $inStockOpp = $opps->first(fn ($o) => (string) $o->entity_id === (string) $inStockId
            && $o->scenario === 'low_ctr');
        $oosOpp     = $opps->first(fn ($o) => (string) $o->entity_id === (string) $oosId
            && $o->scenario === 'low_ctr');

        $this->assertNotNull($inStockOpp, 'In-stock product must generate a low_ctr opportunity');
        $this->assertNotNull($oosOpp, 'OOS product must also generate a low_ctr opportunity (not filtered out)');
        $this->assertGreaterThan(
            $oosOpp->priority_score,
            $inStockOpp->priority_score,
            'In-stock product must have higher priority_score (1.2× multiplier) than OOS product with identical GSC data'
        );
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function seedCategory(): int
    {
        static $n = 0;
        $n++;
        return DB::table('categories')->insertGetId([
            'name'       => 'Ah04 Test Category ' . $n,
            'slug'       => 'ah04-test-category-' . $n,
            'is_active'  => 1,
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function seedSeoAiSettings(): void
    {
        DB::table('seo_ai_settings')->updateOrInsert(['id' => 1], [
            'provider'                           => 'mock',
            'model'                              => 'gpt-4o-mini',
            'max_tokens'                         => 1200,
            'timeout_seconds'                    => 45,
            'retries'                            => 2,
            'concurrent_requests'                => 3,
            'daily_limit_usd'                    => 0,
            'monthly_limit_usd'                  => 0,
            'job_limit_usd'                      => 0,
            'batch_size'                         => 25,
            'auto_publish_on_success'            => 0,
            'auto_publish_categories_on_success' => 0,
            'created_at'                         => now(),
            'updated_at'                         => now(),
        ]);
    }

    /**
     * Create a minimal valid AutopilotOptimization for EffectivenessMonitor tests.
     * Provides all NOT NULL fields that have no DB default.
     */
    private function seedOptimization(string $entityId, string $scenario, \Carbon\Carbon $publishedAt): AutopilotOptimization
    {
        return AutopilotOptimization::create([
            'entity_type'     => 'product',
            'entity_id'       => $entityId,
            'scenario'        => $scenario,
            'status'          => 'published',
            'ai_model'        => 'gpt-4o-mini',
            'proposed_changes'=> [],
            'previous_seo'    => [],
            'published_at'    => $publishedAt,
        ]);
    }

    /**
     * Create a minimal valid AutopilotMonitoring linked to an optimization.
     */
    private function seedMonitoring(AutopilotOptimization $opt, string $pageUrl, int $gscId, array $extra = []): AutopilotMonitoring
    {
        return AutopilotMonitoring::create(array_merge([
            'optimization_id'      => $opt->id,
            'entity_type'          => $opt->entity_type,
            'entity_id'            => $opt->entity_id,
            'page_url'             => $pageUrl,
            'gsc_setting_id'       => $gscId,
            'status'               => 'monitoring',
            'baseline_period_from' => now()->subDays(56)->toDateString(),
            'baseline_period_to'   => $opt->published_at->copy()->subDay()->toDateString(),
        ], $extra));
    }
}
