<?php

namespace Tests\Feature;

use App\Jobs\GscSubmitSitemapJob;
use App\Jobs\SitemapRefreshJob;
use App\Models\GscSetting;
use App\Models\SeoDraft;
use App\Models\SeoTechLog;
use App\Services\CacheService;
use App\Services\Gsc\GscAuthService;
use App\Services\Seo\MockSeoAiProvider;
use App\Services\Seo\SeoAiProvider;
use App\Services\Seo\SeoGenerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Regression tests for AH-SEO-06: Technical SEO
 *
 * §2  robots.txt: single User-agent: *, correct filter patterns
 * §3  Sitemap: per-child lastmod
 * §4  lastmod fix: updated_at set on SEO publish
 * §5  Cache invalidation: sitemap cache cleared after publish
 * §6  SitemapRefreshJob: uniqueId(), cache keys
 * §7  GSC: submitSitemap() method, scope
 * §8  ProductObserver: sitemap cache on SEO field change
 * §11 SeoTechLog: record creation
 * §12 GscSubmitSitemapJob: dispatch and log
 */
class SeoAh06RegressionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->bind(SeoAiProvider::class, fn () => new MockSeoAiProvider());
        $this->seedSeoAiSettings();
    }

    // ══════════════════════════════════════════════════════════════════
    // §2 — robots.txt
    // ══════════════════════════════════════════════════════════════════

    public function test_robots_txt_returns_text_plain(): void
    {
        $response = $this->get('/robots.txt');
        $response->assertOk();
        $this->assertStringContainsString('text/plain', $response->headers->get('Content-Type'));
    }

    public function test_robots_txt_has_single_user_agent_group(): void
    {
        $response = $this->get('/robots.txt');
        $body     = $response->getContent();

        $this->assertStringContainsString('User-agent: *', $body);
        $this->assertStringNotContainsString('User-agent: Yandex', $body);
        $this->assertStringNotContainsString('User-agent: Googlebot', $body);
    }

    public function test_robots_txt_has_sitemap_directive(): void
    {
        $response = $this->get('/robots.txt');
        $body     = $response->getContent();

        $this->assertStringContainsString('Sitemap:', $body);
        $this->assertStringContainsString('/sitemap.xml', $body);
    }

    public function test_robots_txt_filter_params_use_wildcard_prefix(): void
    {
        $response = $this->get('/robots.txt');
        $body     = $response->getContent();

        $this->assertStringContainsString('/*?*brand=*', $body);
        $this->assertStringContainsString('/*?*price_min=*', $body);
        $this->assertStringContainsString('/*?*sort=*', $body);

        // Old incorrect patterns must not be present
        $this->assertStringNotContainsString("\n" . 'Disallow: /*?brand=*', $body);
        $this->assertStringNotContainsString("\n" . 'Disallow: /*?price_min=*', $body);
        $this->assertStringNotContainsString("\n" . 'Disallow: /*?sort=*', $body);
    }

    public function test_robots_txt_disallows_admin_and_technical_paths(): void
    {
        $response = $this->get('/robots.txt');
        $body     = $response->getContent();

        $this->assertStringContainsString('Disallow: /admin', $body);
        $this->assertStringContainsString('Disallow: /health', $body);
        $this->assertStringContainsString('Disallow: /livewire/', $body);
    }

    // ══════════════════════════════════════════════════════════════════
    // §4 — lastmod fix: updated_at set on publish
    // ══════════════════════════════════════════════════════════════════

    public function test_publish_product_draft_sets_updated_at(): void
    {
        $catId     = $this->seedCategory();
        $productId = DB::table('products')->insertGetId([
            'category_id'      => $catId,
            'name'             => 'Масло Test 5W-40',
            'slug'             => 'test-oil-5w40',
            'sku'              => 'T5W40-001',
            'price'            => 4500.00,
            'in_stock'         => 1,
            'quantity'         => 10,
            'is_active'        => 1,
            'meta_title'       => null,
            'meta_description' => null,
            'h1'               => null,
            'created_at'       => now()->subDays(5),
            'updated_at'       => now()->subDays(5),
        ]);

        $seoGen = app(SeoGenerationService::class);
        $seoGen->generateForProduct($productId);

        $before = now()->subSeconds(2);
        $seoGen->publishProductDraft($productId);

        $row = DB::table('products')->where('id', $productId)->first();
        $this->assertNotNull($row->updated_at);
        $this->assertTrue(
            \Carbon\Carbon::parse($row->updated_at)->gte($before),
            'updated_at must be refreshed on SEO publish'
        );
    }

    public function test_publish_category_draft_sets_updated_at(): void
    {
        $catId = DB::table('categories')->insertGetId([
            'name'             => 'Тест категория',
            'slug'             => 'test-cat-seo',
            'is_active'        => 1,
            'sort_order'       => 0,
            'meta_title'       => null,
            'meta_description' => null,
            'h1'               => null,
            'created_at'       => now()->subDays(5),
            'updated_at'       => now()->subDays(5),
        ]);

        $seoGen = app(SeoGenerationService::class);
        $seoGen->generateForCategory($catId);

        $before = now()->subSeconds(2);
        $seoGen->publishCategoryDraft($catId);

        $row = DB::table('categories')->where('id', $catId)->first();
        $this->assertNotNull($row->updated_at);
        $this->assertTrue(
            \Carbon\Carbon::parse($row->updated_at)->gte($before),
            'updated_at must be refreshed on category SEO publish'
        );
    }

    // ══════════════════════════════════════════════════════════════════
    // §5 — Cache invalidation on publish
    // ══════════════════════════════════════════════════════════════════

    public function test_publish_product_draft_forgets_sitemap_product_cache(): void
    {
        Cache::put(CacheService::KEY_SITEMAP_PRODUCTS, '<xml/>', 3600);
        Cache::put(CacheService::KEY_SITEMAP_INDEX,    '<xml/>', 3600);

        $catId     = $this->seedCategory();
        $productId = DB::table('products')->insertGetId([
            'category_id'      => $catId,
            'name'             => 'Масло Cache Test',
            'slug'             => 'oil-cache-test',
            'sku'              => 'OCT-001',
            'price'            => 3000.00,
            'in_stock'         => 1,
            'quantity'         => 1,
            'is_active'        => 1,
            'meta_title'       => null,
            'meta_description' => null,
            'h1'               => null,
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);

        $seoGen = app(SeoGenerationService::class);
        $seoGen->generateForProduct($productId);
        $seoGen->publishProductDraft($productId);

        $this->assertFalse(Cache::has(CacheService::KEY_SITEMAP_PRODUCTS), 'Products sitemap cache must be cleared');
        $this->assertFalse(Cache::has(CacheService::KEY_SITEMAP_INDEX),    'Index sitemap cache must be cleared');
    }

    public function test_publish_category_draft_forgets_sitemap_category_cache(): void
    {
        Cache::put(CacheService::KEY_SITEMAP_CATEGORIES, '<xml/>', 3600);
        Cache::put(CacheService::KEY_SITEMAP_INDEX,      '<xml/>', 3600);

        $catId = DB::table('categories')->insertGetId([
            'name'             => 'Тест категория кеш',
            'slug'             => 'test-cat-cache',
            'is_active'        => 1,
            'sort_order'       => 0,
            'meta_title'       => null,
            'meta_description' => null,
            'h1'               => null,
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);

        $seoGen = app(SeoGenerationService::class);
        $seoGen->generateForCategory($catId);
        $seoGen->publishCategoryDraft($catId);

        $this->assertFalse(Cache::has(CacheService::KEY_SITEMAP_CATEGORIES), 'Categories sitemap cache must be cleared');
        $this->assertFalse(Cache::has(CacheService::KEY_SITEMAP_INDEX),      'Index sitemap cache must be cleared');
    }

    // ══════════════════════════════════════════════════════════════════
    // §6 — SitemapRefreshJob
    // ══════════════════════════════════════════════════════════════════

    public function test_sitemap_refresh_job_has_unique_id_per_entity_type(): void
    {
        $jobAll      = new SitemapRefreshJob('all');
        $jobProduct  = new SitemapRefreshJob('product');
        $jobCategory = new SitemapRefreshJob('category');

        $this->assertSame('sitemap_refresh_all',      $jobAll->uniqueId());
        $this->assertSame('sitemap_refresh_product',  $jobProduct->uniqueId());
        $this->assertSame('sitemap_refresh_category', $jobCategory->uniqueId());
    }

    public function test_sitemap_refresh_job_clears_product_keys(): void
    {
        Cache::put(CacheService::KEY_SITEMAP_PRODUCTS, '<xml/>', 3600);
        Cache::put(CacheService::KEY_SITEMAP_INDEX,    '<xml/>', 3600);

        (new SitemapRefreshJob('product'))->handle();

        $this->assertFalse(Cache::has(CacheService::KEY_SITEMAP_PRODUCTS));
        $this->assertFalse(Cache::has(CacheService::KEY_SITEMAP_INDEX));
    }

    public function test_sitemap_refresh_job_clears_all_keys(): void
    {
        Cache::put(CacheService::KEY_SITEMAP_PRODUCTS,    '<xml/>', 3600);
        Cache::put(CacheService::KEY_SITEMAP_CATEGORIES,  '<xml/>', 3600);
        Cache::put(CacheService::KEY_SITEMAP_BRANDS,      '<xml/>', 3600);
        Cache::put(CacheService::KEY_SITEMAP_INDEX,       '<xml/>', 3600);

        (new SitemapRefreshJob('all'))->handle();

        $this->assertFalse(Cache::has(CacheService::KEY_SITEMAP_PRODUCTS));
        $this->assertFalse(Cache::has(CacheService::KEY_SITEMAP_CATEGORIES));
        $this->assertFalse(Cache::has(CacheService::KEY_SITEMAP_BRANDS));
        $this->assertFalse(Cache::has(CacheService::KEY_SITEMAP_INDEX));
    }

    public function test_sitemap_refresh_job_has_five_minute_unique_window(): void
    {
        $job = new SitemapRefreshJob('product');
        $this->assertSame(300, $job->uniqueFor);
    }

    // ══════════════════════════════════════════════════════════════════
    // §7 — GSC: scope and submitSitemap
    // ══════════════════════════════════════════════════════════════════

    public function test_gsc_auth_service_uses_read_write_scope(): void
    {
        $ref   = new \ReflectionClass(GscAuthService::class);
        $const = $ref->getConstant('SCOPE');

        $this->assertSame(
            'https://www.googleapis.com/auth/webmasters',
            $const,
            'Scope must be webmasters (read-write) to allow sitemap submission'
        );
        $this->assertStringNotContainsString('.readonly', $const);
    }

    public function test_gsc_api_client_has_submit_sitemap_method(): void
    {
        $this->assertTrue(
            method_exists(\App\Services\Gsc\GscApiClient::class, 'submitSitemap'),
            'GscApiClient must have submitSitemap() method'
        );
    }

    public function test_gsc_auth_service_has_clear_cached_token_method(): void
    {
        $this->assertTrue(
            method_exists(GscAuthService::class, 'clearCachedToken'),
            'GscAuthService must have clearCachedToken() for scope upgrade invalidation'
        );
    }

    // ══════════════════════════════════════════════════════════════════
    // §8 — ProductObserver: sitemap cache invalidation
    // ══════════════════════════════════════════════════════════════════

    public function test_product_observer_forgets_sitemap_on_seo_field_change(): void
    {
        $catId     = $this->seedCategory();
        $productId = DB::table('products')->insertGetId([
            'category_id'      => $catId,
            'name'             => 'Масло Observer Test',
            'slug'             => 'oil-observer-test',
            'sku'              => 'OBT-001',
            'price'            => 2000.00,
            'in_stock'         => 1,
            'quantity'         => 1,
            'is_active'        => 1,
            'meta_title'       => null,
            'meta_description' => null,
            'h1'               => null,
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);

        Cache::put(CacheService::KEY_SITEMAP_PRODUCTS, '<xml/>', 3600);
        Cache::put(CacheService::KEY_SITEMAP_INDEX,    '<xml/>', 3600);

        $product = \App\Models\Product::find($productId);
        $product->meta_title = 'Масло Observer Test — Autohimiki.kz';
        $product->save();

        $this->assertFalse(Cache::has(CacheService::KEY_SITEMAP_PRODUCTS), 'Observer must clear products sitemap cache on meta_title change');
        $this->assertFalse(Cache::has(CacheService::KEY_SITEMAP_INDEX),    'Observer must clear index sitemap cache on meta_title change');
    }

    // ══════════════════════════════════════════════════════════════════
    // §11 — SeoTechLog
    // ══════════════════════════════════════════════════════════════════

    public function test_seo_tech_log_record_creates_entry(): void
    {
        SeoTechLog::record('sitemap_refresh', 'manual', ['type' => 'all']);

        $log = SeoTechLog::where('type', 'sitemap_refresh')->first();
        $this->assertNotNull($log);
        $this->assertSame('manual', $log->source);
        $this->assertSame('all', $log->details['type']);
    }

    public function test_seo_tech_log_record_without_details(): void
    {
        SeoTechLog::record('sitemap_refresh', 'scheduler');

        $log = SeoTechLog::where('type', 'sitemap_refresh')->first();
        $this->assertNotNull($log);
        $this->assertNull($log->details);
    }

    // ══════════════════════════════════════════════════════════════════
    // §12 — GscSubmitSitemapJob
    // ══════════════════════════════════════════════════════════════════

    public function test_gsc_submit_sitemap_job_can_be_dispatched(): void
    {
        Queue::fake();

        GscSubmitSitemapJob::dispatch('https://autohimiki.kz/sitemap.xml');

        Queue::assertPushed(GscSubmitSitemapJob::class, fn ($job) =>
            $job->sitemapUrl === 'https://autohimiki.kz/sitemap.xml'
        );
    }

    public function test_gsc_submit_sitemap_job_skips_when_no_setting(): void
    {
        $job = new GscSubmitSitemapJob('https://autohimiki.kz/sitemap.xml');

        $mockClient = $this->createMock(\App\Services\Gsc\GscApiClient::class);
        $mockClient->expects($this->never())->method('submitSitemap');

        $job->handle($mockClient);
    }

    // ══════════════════════════════════════════════════════════════════
    // §3 — Sitemap index per-child lastmod
    // ══════════════════════════════════════════════════════════════════

    public function test_sitemap_controller_has_child_lastmod_method(): void
    {
        $ref = new \ReflectionClass(\App\Http\Controllers\SitemapController::class);
        $this->assertTrue(
            $ref->hasMethod('childLastmod'),
            'SitemapController must have childLastmod() for per-child lastmod'
        );
    }

    public function test_sitemap_index_response_is_xml(): void
    {
        $response = $this->get('/sitemap.xml');
        $response->assertOk();
        $this->assertStringContainsString('xml', $response->headers->get('Content-Type'));
    }

    // ══════════════════════════════════════════════════════════════════
    // Helpers
    // ══════════════════════════════════════════════════════════════════

    private function seedCategory(): int
    {
        static $n = 0;
        $n++;
        return DB::table('categories')->insertGetId([
            'name'       => 'AH-06 Category ' . $n,
            'slug'       => 'ah06-category-' . $n,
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
}
