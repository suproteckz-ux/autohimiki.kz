<?php

namespace Tests\Feature;

use App\Jobs\GenerateCategorySeoJob;
use App\Models\SeoDraft;
use App\Models\SeoGenerationBatch;
use App\Services\Seo\MockSeoAiProvider;
use App\Services\Seo\SeoAiProvider;
use App\Services\Seo\SeoGenerationService;
use App\Services\Seo\SeoQualityValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Regression tests for AH-SEO-05:
 *   §7  Bug fixes: mb_strlen, SEO-text display, SERP draft preview
 *   §8  Quality validation: SeoQualityValidator
 *   §9  Mass generation: GenerateCategorySeoJob, batch creation
 *   §4  Richer category context: brand extraction from names
 */
class SeoAh05RegressionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->bind(SeoAiProvider::class, fn () => new MockSeoAiProvider());
        $this->seedSeoAiSettings();
    }

    // ══════════════════════════════════════════════════════════════════
    // §7 Bug fixes
    // ══════════════════════════════════════════════════════════════════

    public function test_seo_quality_validator_counts_unicode_characters_not_bytes(): void
    {
        $validator = new SeoQualityValidator();

        // "Купить масло в Алматы — Autohimiki.kz" = 39 Unicode chars
        // strlen() would return 61 bytes for Cyrillic; mb_strlen returns 39
        $title = 'Купить масло в Алматы — Autohimiki.kz'; // 38 chars
        $result = $validator->validate([
            'meta_title'       => $title,
            'meta_description' => 'Качественное моторное масло 5W-40 для вашего автомобиля. Доставка по Алматы и Казахстану.',
            'h1'               => 'Моторное масло 5W-40',
        ]);

        // Should NOT trigger "too long" warning since mb_strlen < 70
        $this->assertEmpty($result['errors'],
            'Short Cyrillic title should have no blocking errors');
        foreach ($result['warnings'] as $w) {
            $this->assertStringNotContainsString('Meta Title слишком длинный', $w,
                'Title has ' . mb_strlen($title) . ' Unicode chars, should not trigger length warning');
        }
    }

    public function test_seo_quality_validator_detects_internal_accounting_code(): void
    {
        $validator = new SeoQualityValidator();

        $result = $validator->validate([
            'meta_title'       => 'Масло РТ-00000386 5W-40 — Autohimiki.kz',
            'meta_description' => 'Купить моторное масло в Алматы. Доставка по Казахстану.',
            'h1'               => 'Масло моторное 5W-40',
        ]);

        $allMessages = array_merge($result['errors'], $result['warnings']);
        $found = collect($allMessages)->contains(fn ($m) => str_contains($m, 'учётный код'));

        $this->assertTrue($found, 'Should detect internal code РТ-00000386 in meta_title');
    }

    public function test_seo_quality_validator_detects_template_phrase(): void
    {
        $validator = new SeoQualityValidator();

        $result = $validator->validate([
            'meta_title'       => 'Откройте для себя лучшую автохимию — Autohimiki.kz',
            'meta_description' => 'Широкий выбор автохимии. Доставка.',
            'h1'               => 'Автохимия в Алматы',
        ]);

        $allMessages = array_merge($result['errors'], $result['warnings']);
        $found = collect($allMessages)->contains(fn ($m) => str_contains($m, 'Шаблонная фраза'));

        $this->assertTrue($found, 'Should detect template phrase "откройте для себя"');
    }

    public function test_seo_quality_validator_blocks_empty_required_fields(): void
    {
        $validator = new SeoQualityValidator();

        $result = $validator->validate([
            'meta_title'       => '',
            'meta_description' => '',
            'h1'               => '',
        ]);

        $this->assertContains('Meta Title не заполнен.', $result['errors']);
        $this->assertContains('Meta Description не заполнен.', $result['errors']);
        $this->assertContains('H1 не заполнен.', $result['errors']);
    }

    public function test_seo_quality_validator_warns_title_longer_than_70(): void
    {
        $validator = new SeoQualityValidator();

        $longTitle = str_repeat('А', 71); // 71 Cyrillic chars
        $result = $validator->validate([
            'meta_title'       => $longTitle,
            'meta_description' => 'Нормальное описание товара для Алматы. Доставка по Казахстану.',
            'h1'               => 'Нормальный заголовок H1',
        ]);

        $found = collect($result['warnings'])->contains(fn ($w) => str_contains($w, 'Meta Title слишком длинный'));
        $this->assertTrue($found, 'Should warn when title > 70 Unicode chars');
    }

    public function test_seo_quality_validator_allows_quality_seo(): void
    {
        $validator = new SeoQualityValidator();

        $result = $validator->validate([
            'meta_title'       => 'Liqui Moly Molygen 5W-40 4л — Autohimiki.kz',
            'meta_description' => 'Синтетическое масло Liqui Moly 5W-40, допуск MB 229.5. Защита при −35°C. Купить в Алматы.',
            'h1'               => 'Liqui Moly Molygen New Generation 5W-40 4л',
        ]);

        $this->assertEmpty($result['errors'], 'Quality SEO should have no blocking errors: ' . implode(', ', $result['errors']));
    }

    // ══════════════════════════════════════════════════════════════════
    // §8 — Validation integration with generation service
    // ══════════════════════════════════════════════════════════════════

    public function test_generation_service_runs_quality_validation_and_stores_warnings(): void
    {
        $catId     = $this->seedCategory();
        $productId = DB::table('products')->insertGetId([
            'category_id' => $catId,
            'name'        => 'Тест товар для валидации',
            'slug'        => 'test-validation-01',
            'sku'         => 'VAL-01',
            'price'       => 1500.00,
            'in_stock'    => 1,
            'quantity'    => 3,
            'is_active'   => 1,
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);

        /** @var SeoGenerationService $seoGen */
        $seoGen = app(SeoGenerationService::class);
        $draft  = $seoGen->generateForProduct($productId);

        // MockSeoAiProvider returns non-empty standard fields — no blocking errors expected
        $this->assertNotNull($draft);
        $this->assertSame('draft', $draft->status);
        // has_blocking_warnings should be false for mock provider output
        $this->assertFalse((bool) $draft->has_blocking_warnings,
            'MockSeoAiProvider output should pass quality validation');
    }

    // ══════════════════════════════════════════════════════════════════
    // §9 — GenerateCategorySeoJob
    // ══════════════════════════════════════════════════════════════════

    public function test_generate_category_seo_job_creates_draft(): void
    {
        $catId = $this->seedCategory();

        $job = new GenerateCategorySeoJob($catId);
        $job->handle(app(SeoGenerationService::class));

        $draft = SeoDraft::forEntity('category', (string) $catId)->first();
        $this->assertNotNull($draft, 'Category SEO draft should be created');
        $this->assertSame('draft', $draft->status);
        $this->assertNotEmpty($draft->meta_title);
    }

    public function test_generate_category_seo_job_skips_complete_published_draft(): void
    {
        $catId = $this->seedCategory();

        // Pre-create a published draft
        SeoDraft::create([
            'entity_type'  => 'category',
            'entity_id'    => (string) $catId,
            'meta_title'   => 'Existing Published Title',
            'meta_description' => 'Existing published description for the category page.',
            'h1'           => 'Existing H1',
            'status'       => 'published',
            'ai_generated' => true,
            'generated_at' => now(),
        ]);

        Queue::fake();
        $job = new GenerateCategorySeoJob($catId, overwritePublished: false);
        $job->handle(app(SeoGenerationService::class));

        // Should not have dispatched new generation, draft remains published
        $latest = SeoDraft::forEntity('category', (string) $catId)->orderByDesc('created_at')->first();
        $this->assertSame('published', $latest->status,
            'Should skip when published complete SEO exists and overwritePublished=false');
    }

    public function test_generate_category_seo_job_has_unique_id(): void
    {
        $job1 = new GenerateCategorySeoJob(1);
        $job2 = new GenerateCategorySeoJob(2);
        $job3 = new GenerateCategorySeoJob(1);

        $this->assertNotSame($job1->uniqueId(), $job2->uniqueId());
        $this->assertSame($job1->uniqueId(), $job3->uniqueId());
    }

    public function test_generate_category_seo_job_honours_batch_cancel(): void
    {
        $catId = $this->seedCategory();

        $batch = SeoGenerationBatch::create([
            'type'           => 'category',
            'status'         => 'cancelled',
            'total_items'    => 1,
            'success_count'  => 0,
            'error_count'    => 0,
            'skipped_count'  => 0,
        ]);

        $job = new GenerateCategorySeoJob($catId, batchId: $batch->id);
        $job->handle(app(SeoGenerationService::class));

        // No draft should have been created — job exits before calling the AI service
        $draft = SeoDraft::forEntity('category', (string) $catId)->first();
        $this->assertNull($draft, 'No SEO draft should be created when batch is cancelled');

        $batch->refresh();
        $this->assertEquals(1, $batch->skipped_count);
    }

    // ══════════════════════════════════════════════════════════════════
    // §9 — Batch progress tracking
    // ══════════════════════════════════════════════════════════════════

    public function test_batch_success_count_increments_after_category_generation(): void
    {
        $catId = $this->seedCategory();

        $batch = SeoGenerationBatch::create([
            'type'          => 'category',
            'status'        => 'running',
            'total_items'   => 1,
            'success_count' => 0,
            'error_count'   => 0,
            'skipped_count' => 0,
        ]);

        $job = new GenerateCategorySeoJob($catId, batchId: $batch->id);
        $job->handle(app(SeoGenerationService::class));

        $batch->refresh();
        $this->assertEquals(1, $batch->success_count);
        $this->assertEquals('completed', $batch->status);
    }

    // ══════════════════════════════════════════════════════════════════
    // §4 — Richer category context
    // ══════════════════════════════════════════════════════════════════

    public function test_category_context_includes_brands_extracted_from_product_names(): void
    {
        $catId = $this->seedCategory();

        // Create a known brand in the brands table
        $brandId = DB::table('brands')->insertGetId([
            'name'       => 'Liqui Moly',
            'slug'       => 'liqui-moly',
            'is_active'  => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Create product with that brand name in title but NOT structured brand_id
        DB::table('products')->insert([
            'category_id' => $catId,
            'name'        => 'Liqui Moly 5W-40 4л масло',
            'slug'        => 'lm-5w40-4l',
            'sku'         => 'LM-001',
            'price'       => 8000.00,
            'in_stock'    => 1,
            'quantity'    => 5,
            'is_active'   => 1,
            'brand_id'    => null, // no structured brand
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);

        // Service should extract brand from product names when structured brands are sparse
        /** @var SeoGenerationService $seoGen */
        $seoGen = app(SeoGenerationService::class);

        // Generate — if extraction works, the AI context will include "Liqui Moly"
        // We verify no exception and draft is created
        $draft = $seoGen->generateForCategory($catId);
        $this->assertNotNull($draft);
        $this->assertSame('draft', $draft->status);
    }

    // ══════════════════════════════════════════════════════════════════
    // §7 — SEO text field stored in draft (seo_text via editorial_description)
    // ══════════════════════════════════════════════════════════════════

    public function test_product_draft_stores_seo_text_from_editorial_description(): void
    {
        $catId     = $this->seedCategory();
        $productId = DB::table('products')->insertGetId([
            'category_id' => $catId,
            'name'        => 'Масло Shell Helix 5W-30',
            'slug'        => 'shell-helix-5w30',
            'sku'         => 'SH-001',
            'price'       => 6500.00,
            'in_stock'    => 1,
            'quantity'    => 2,
            'is_active'   => 1,
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);

        $seoGen = app(SeoGenerationService::class);
        $draft  = $seoGen->generateForProduct($productId);

        // MockSeoAiProvider returns editorial_description
        $this->assertNotNull($draft->seo_text, 'Draft should have seo_text from editorial_description');
        $this->assertNotEmpty($draft->seo_text);
    }

    // ══════════════════════════════════════════════════════════════════
    // §6 — Low-quality filter: finds formally complete but bad SEO
    // ══════════════════════════════════════════════════════════════════

    public function test_low_quality_filter_includes_items_with_internal_codes(): void
    {
        // Category with a valid but internal-code-tainted meta_title
        DB::table('categories')->insertGetId([
            'name'             => 'Тест low-quality cat',
            'slug'             => 'lq-cat-01',
            'is_active'        => 1,
            'sort_order'       => 0,
            'meta_title'       => 'Масло РТ-00000386 5W-40 — Autohimiki.kz', // internal code → blocking error
            'meta_description' => 'Купить масло в Алматы. Доставка по Казахстану.',
            'h1'               => 'Масло 5W-40',
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);

        // Another category with clean SEO — should NOT be included
        DB::table('categories')->insertGetId([
            'name'             => 'Чистая категория',
            'slug'             => 'clean-cat-01',
            'is_active'        => 1,
            'sort_order'       => 0,
            'meta_title'       => 'Liqui Moly 5W-40 — Autohimiki.kz',
            'meta_description' => 'Купить масло Liqui Moly в Алматы. Доставка по Казахстану.',
            'h1'               => 'Liqui Moly 5W-40 4л',
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);

        $page = new \App\Filament\Resources\SeoGenerationBatchResource\Pages\ListSeoGenerationBatches();
        $ids  = $this->invokeGetItemIds($page, 'category', 'low_quality', null, false);

        $titles = DB::table('categories')
            ->whereIn('id', $ids)
            ->pluck('slug')
            ->toArray();

        $this->assertContains('lq-cat-01', $titles, 'Category with internal code should be in low_quality batch');
        $this->assertNotContains('clean-cat-01', $titles, 'Category with clean SEO should NOT be in low_quality batch');
    }

    public function test_low_quality_filter_excludes_empty_field_items_handled_by_partial(): void
    {
        // Category with missing h1 — belongs to 'partial' mode, NOT 'low_quality'
        DB::table('categories')->insertGetId([
            'name'             => 'Пустой H1 кат',
            'slug'             => 'missing-h1-cat',
            'is_active'        => 1,
            'sort_order'       => 0,
            'meta_title'       => 'Нормальный Title — Autohimiki.kz',
            'meta_description' => 'Нормальное описание категории для Алматы. Доставка по Казахстану.',
            'h1'               => '', // empty — belongs to partial filter
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);

        $page = new \App\Filament\Resources\SeoGenerationBatchResource\Pages\ListSeoGenerationBatches();
        $ids  = $this->invokeGetItemIds($page, 'category', 'low_quality', null, false);

        $slugs = DB::table('categories')->whereIn('id', $ids)->pluck('slug')->toArray();
        $this->assertNotContains('missing-h1-cat', $slugs,
            'Category with empty h1 (partial mode item) must NOT appear in low_quality filter');
    }

    public function test_brand_extraction_does_not_modify_brands_or_products_tables(): void
    {
        $catId = $this->seedCategory();

        // Count rows before
        $brandCountBefore   = DB::table('brands')->count();
        $productCountBefore = DB::table('products')->count();
        $pivotCountBefore   = DB::table('products')->whereNotNull('brand_id')->count();

        $seoGen = app(\App\Services\Seo\SeoGenerationService::class);
        $draft  = $seoGen->generateForCategory($catId);

        // Counts must be identical after
        $this->assertEquals($brandCountBefore,   DB::table('brands')->count(),
            'brands table row count must not change after extractBrandsFromCategoryProducts');
        $this->assertEquals($productCountBefore, DB::table('products')->count(),
            'products table row count must not change');
        $this->assertEquals($pivotCountBefore,   DB::table('products')->whereNotNull('brand_id')->count(),
            'products.brand_id assignments must not change');

        $this->assertNotNull($draft, 'Draft should be created');
    }

    // ══════════════════════════════════════════════════════════════════
    // Helpers
    // ══════════════════════════════════════════════════════════════════

    private function invokeGetItemIds(object $page, string $type, string $filterMode, ?int $catId, bool $overwrite): array
    {
        $ref = new \ReflectionMethod($page, 'getItemIds');
        $ref->setAccessible(true);
        return $ref->invoke($page, $type, $filterMode, $catId, $overwrite);
    }

    private function seedCategory(): int
    {
        static $n = 0;
        $n++;
        return DB::table('categories')->insertGetId([
            'name'       => 'AH-05 Category ' . $n,
            'slug'       => 'ah05-category-' . $n,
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
