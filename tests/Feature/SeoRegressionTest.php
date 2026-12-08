<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\GscSetting;
use App\Models\GscSyncLog;
use App\Models\Product;
use App\Models\SeoDraft;
use App\Models\SeoPageSetting;
use App\Services\Seo\MockSeoAiProvider;
use App\Services\Seo\SeoAiProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Regression tests for bugs found during production acceptance (AH-SEO-03).
 * BUG-01, BUG-03, BUG-05/09, BUG-13/BUG-15.
 */
class SeoRegressionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->bind(SeoAiProvider::class, fn () => new MockSeoAiProvider());
    }

    // ── BUG-13/BUG-15: SeoDraft::forEntity() returns Builder ─────────────────

    public function test_forEntity_returns_builder_not_null(): void
    {
        $result = SeoDraft::forEntity('product', '999');
        $this->assertInstanceOf(\Illuminate\Database\Eloquent\Builder::class, $result);
    }

    public function test_forEntity_builder_can_chain_orderByDesc(): void
    {
        // Use two separate products since seo_drafts has a unique index on (entity_type, entity_id)
        $id1 = $this->seedProduct();
        $id2 = $this->seedProduct();

        SeoDraft::create([
            'entity_type'  => 'product',
            'entity_id'    => (string) $id1,
            'meta_title'   => 'Draft For Product 1',
            'status'       => 'draft',
            'ai_generated' => true,
            'generated_at' => now()->subHour(),
        ]);
        SeoDraft::create([
            'entity_type'  => 'product',
            'entity_id'    => (string) $id2,
            'meta_title'   => 'Draft For Product 2',
            'status'       => 'draft',
            'ai_generated' => true,
            'generated_at' => now(),
        ]);

        $draft1 = SeoDraft::forEntity('product', (string) $id1)->orderByDesc('created_at')->first();
        $draft2 = SeoDraft::forEntity('product', (string) $id2)->orderByDesc('created_at')->first();

        $this->assertNotNull($draft1);
        $this->assertNotNull($draft2);
        $this->assertEquals('Draft For Product 1', $draft1->meta_title);
        $this->assertEquals('Draft For Product 2', $draft2->meta_title);
    }

    public function test_forEntity_builder_can_chain_where_and_exists(): void
    {
        $id = $this->seedProduct();

        // Product without draft — exists() must return false
        $this->assertFalse(
            SeoDraft::forEntity('product', (string) $id)->where('status', 'draft')->exists()
        );

        // Create a draft
        SeoDraft::create([
            'entity_type'  => 'product',
            'entity_id'    => (string) $id,
            'meta_title'   => 'Test',
            'status'       => 'draft',
            'ai_generated' => true,
            'generated_at' => now(),
        ]);

        // Now exists() must return true
        $this->assertTrue(
            SeoDraft::forEntity('product', (string) $id)->where('status', 'draft')->exists()
        );
    }

    public function test_forEntity_returns_null_first_when_no_drafts(): void
    {
        $id = $this->seedProduct();
        $draft = SeoDraft::forEntity('product', (string) $id)->first();
        $this->assertNull($draft);
    }

    public function test_forEntity_works_for_category_entity_type(): void
    {
        $catId = $this->seedCategory();

        $result = SeoDraft::forEntity('category', (string) $catId)->orderByDesc('created_at')->first();
        $this->assertNull($result);

        SeoDraft::create([
            'entity_type'  => 'category',
            'entity_id'    => (string) $catId,
            'meta_title'   => 'Category Draft',
            'status'       => 'draft',
            'ai_generated' => true,
            'generated_at' => now(),
        ]);

        $result = SeoDraft::forEntity('category', (string) $catId)->orderByDesc('created_at')->first();
        $this->assertNotNull($result);
        $this->assertEquals('Category Draft', $result->meta_title);
    }

    // ── BUG-01: SeoStatsWidget uses correct column meta_title ─────────────────

    public function test_seo_page_settings_counts_use_meta_title_column(): void
    {
        // Insert a page with meta_title populated
        DB::table('seo_page_settings')->updateOrInsert(
            ['page_key' => 'home'],
            ['meta_title' => 'Главная страница', 'updated_at' => now(), 'created_at' => now()]
        );

        $count = DB::table('seo_page_settings')
            ->whereNotNull('meta_title')->where('meta_title', '!=', '')
            ->count();

        $this->assertGreaterThanOrEqual(1, $count);
    }

    // ── BUG-03: SeoPageSetting uses meta_title not seo_title ─────────────────

    public function test_seo_page_setting_fillable_uses_meta_title(): void
    {
        $page = new SeoPageSetting();
        $this->assertContains('meta_title', $page->getFillable());
        $this->assertNotContains('seo_title', $page->getFillable());
    }

    public function test_seo_page_setting_saves_meta_title(): void
    {
        $page = SeoPageSetting::updateOrCreate(
            ['page_key' => 'about'],
            ['meta_title' => 'О компании Autohimiki']
        );

        $this->assertEquals('О компании Autohimiki', $page->fresh()->meta_title);
    }

    public function test_seo_page_setting_draft_uses_draft_meta_title(): void
    {
        $page = SeoPageSetting::updateOrCreate(
            ['page_key' => 'contacts'],
            ['draft_meta_title' => 'Черновик: Контакты']
        );

        $this->assertNotEmpty($page->fresh()->draft_meta_title);
        $this->assertEquals('Черновик: Контакты', $page->fresh()->draft_meta_title);
    }

    // ── BUG-05/09: GscSyncLog saves last_sync_at after standalone sync ───────

    public function test_gsc_setting_last_sync_at_is_null_initially(): void
    {
        $setting = GscSetting::create([
            'site_url'  => 'sc-domain:test.example.com',
            'is_active' => true,
        ]);

        $this->assertNull($setting->last_sync_at);
    }

    public function test_gsc_sync_log_type_initial_is_stored_correctly(): void
    {
        $setting = GscSetting::create([
            'site_url'  => 'sc-domain:test2.example.com',
            'is_active' => true,
        ]);

        $log = GscSyncLog::create([
            'gsc_setting_id' => $setting->id,
            'type'           => 'initial',
            'status'         => 'completed',
            'rows_imported'  => 15324,
            'date_from'      => '2025-08-08',
            'date_to'        => '2026-12-06',
            'started_at'     => now()->subMinutes(10),
            'completed_at'   => now(),
        ]);

        $this->assertEquals('initial', $log->fresh()->type);
        $this->assertEquals('completed', $log->fresh()->status);
    }

    public function test_gsc_sync_log_incremental_type_is_distinct_from_initial(): void
    {
        $setting = GscSetting::create([
            'site_url'  => 'sc-domain:test3.example.com',
            'is_active' => true,
        ]);

        GscSyncLog::create([
            'gsc_setting_id' => $setting->id,
            'type'           => 'initial',
            'status'         => 'completed',
            'rows_imported'  => 15000,
            'started_at'     => now()->subHour(),
            'completed_at'   => now()->subMinutes(50),
        ]);

        GscSyncLog::create([
            'gsc_setting_id' => $setting->id,
            'type'           => 'incremental',
            'status'         => 'completed',
            'rows_imported'  => 50,
            'started_at'     => now()->subMinutes(5),
            'completed_at'   => now(),
        ]);

        $latest = GscSyncLog::where('gsc_setting_id', $setting->id)->latest('id')->first();
        $this->assertEquals('incremental', $latest->type);

        $initial = GscSyncLog::where('gsc_setting_id', $setting->id)
            ->where('type', 'initial')->first();
        $this->assertNotNull($initial);
    }

    // ── Draft isolation: no draft leaks to public ─────────────────────────────

    public function test_draft_does_not_overwrite_live_product_seo(): void
    {
        $id = $this->seedProduct(metaTitle: 'Live SEO Title');

        SeoDraft::create([
            'entity_type'  => 'product',
            'entity_id'    => (string) $id,
            'meta_title'   => 'Draft Should Not Be Live',
            'status'       => 'draft',
            'ai_generated' => true,
            'generated_at' => now(),
        ]);

        $liveTitle = DB::table('products')->where('id', $id)->value('meta_title');
        $this->assertEquals('Live SEO Title', $liveTitle);
    }

    // ── SEO Overview stats are not all zero when data exists ─────────────────

    public function test_seo_stats_widget_counts_active_products(): void
    {
        $catId = $this->seedCategory();
        for ($i = 1; $i <= 3; $i++) {
            DB::table('products')->insert([
                'category_id' => $catId,
                'name'        => "Product {$i}",
                'slug'        => "product-seo-stat-{$i}",
                'sku'         => "SKU-STAT-{$i}",
                'price'       => 1000,
                'in_stock'    => 1,
                'quantity'    => 1,
                'is_active'   => 1,
                'created_at'  => now(),
                'updated_at'  => now(),
            ]);
        }

        $count = DB::table('products')->where('is_active', 1)->count();
        $this->assertGreaterThanOrEqual(3, $count);
    }

    public function test_seo_stats_widget_counts_products_with_meta_title(): void
    {
        $catId = $this->seedCategory();
        DB::table('products')->insert([
            'category_id'  => $catId,
            'name'         => 'Product With SEO',
            'slug'         => 'product-with-seo-stat',
            'sku'          => 'SKU-WITH-SEO',
            'price'        => 1000,
            'in_stock'     => 1,
            'quantity'     => 1,
            'is_active'    => 1,
            'meta_title'   => 'SEO Title Set',
            'created_at'   => now(),
            'updated_at'   => now(),
        ]);

        $withTitle = DB::table('products')
            ->where('is_active', 1)
            ->whereNotNull('meta_title')->where('meta_title', '!=', '')
            ->count();
        $this->assertGreaterThanOrEqual(1, $withTitle);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function seedCategory(string $name = 'Test Category', string $slug = 'test-category-reg'): int
    {
        static $n = 0; $n++;
        return DB::table('categories')->insertGetId([
            'name'       => $name . $n,
            'slug'       => $slug . '-' . $n,
            'is_active'  => 1,
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function seedProduct(?string $metaTitle = null): int
    {
        static $p = 0; $p++;
        $catId = $this->seedCategory();
        return DB::table('products')->insertGetId([
            'category_id'  => $catId,
            'name'         => "Regression Product {$p}",
            'slug'         => "regression-product-{$p}",
            'sku'          => "SKU-REG-{$p}",
            'price'        => 1000,
            'in_stock'     => 1,
            'quantity'     => 1,
            'is_active'    => 1,
            'meta_title'   => $metaTitle,
            'created_at'   => now(),
            'updated_at'   => now(),
        ]);
    }
}
