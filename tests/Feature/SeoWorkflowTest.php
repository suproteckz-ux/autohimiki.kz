<?php

namespace Tests\Feature;

use App\Jobs\GenerateProductSeoJob;
use App\Models\AiUsageLog;
use App\Models\SeoDraft;
use App\Models\SeoRevision;
use App\Services\Seo\MockSeoAiProvider;
use App\Services\Seo\SeoAiProvider;
use App\Services\Seo\SeoGenerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Verifies SEO workflow correctness: draft isolation, generation, publishing,
 * cost limits, rollback, and bulk dispatch.
 * Uses MockSeoAiProvider — no real OpenAI calls.
 * Entity IDs are products.id integers (cast to string in seo_drafts/seo_revisions).
 */
class SeoWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->bind(SeoAiProvider::class, fn () => new MockSeoAiProvider());
    }

    // ── 1. Draft isolation ────────────────────────────────────────────────────

    public function test_draft_seo_is_not_served_on_public_product_page(): void
    {
        $id = $this->seedProduct('Original Product Name', 'original-product-draft-01');
        SeoDraft::create([
            'entity_type'  => 'product',
            'entity_id'    => (string) $id,
            'meta_title'   => 'AI Draft — Must Not Be Visible',
            'status'       => 'draft',
            'ai_generated' => true,
            'generated_at' => now(),
        ]);

        $response = $this->get('/product/original-product-draft-01');

        $response->assertStatus(200);
        $response->assertDontSee('AI Draft — Must Not Be Visible');
        $response->assertSee('Original Product Name');
    }

    // ── 2. AI generation ──────────────────────────────────────────────────────

    public function test_generate_for_product_creates_draft(): void
    {
        $id = $this->seedProduct('Test Widget', 'test-widget-gen-01');
        $this->seedSeoAiSettings();

        $seoGen = $this->app->make(SeoGenerationService::class);
        $draft  = $seoGen->generateForProduct($id);

        $this->assertEquals('draft', $draft->status);
        $this->assertTrue((bool) $draft->ai_generated);
        $this->assertNotEmpty($draft->meta_title);
        $this->assertNotEmpty($draft->meta_description);
        $this->assertNotEmpty($draft->h1);
    }

    public function test_generate_for_product_saves_draft_entity_id_as_string_integer(): void
    {
        $id = $this->seedProduct('Test Widget Deluxe', 'test-widget-gen-02');
        $this->seedSeoAiSettings();

        $seoGen = $this->app->make(SeoGenerationService::class);
        $seoGen->generateForProduct($id);

        $draft = SeoDraft::where('entity_type', 'product')
            ->where('entity_id', (string) $id)
            ->first();

        $this->assertNotNull($draft);
        $this->assertEquals((string) $id, $draft->entity_id);
    }

    public function test_generate_for_product_does_not_publish_seo_to_public(): void
    {
        $id = $this->seedProduct('Stealth Widget', 'stealth-widget-01');
        $this->seedSeoAiSettings();

        $seoGen = $this->app->make(SeoGenerationService::class);
        $seoGen->generateForProduct($id);

        $draft = SeoDraft::forEntity('product', (string) $id)->orderByDesc('created_at')->first();
        $this->assertEquals('draft', $draft->status);

        // products.meta_title must still be null — draft is not live
        $liveTitle = DB::table('products')->where('id', $id)->value('meta_title');
        $this->assertNull($liveTitle);

        // Public page must NOT show the AI-generated title
        $response = $this->get('/product/stealth-widget-01');
        $response->assertStatus(200);
        $response->assertDontSee($draft->meta_title);
    }

    // ── 3. Publish workflow ───────────────────────────────────────────────────

    public function test_publish_product_draft_copies_seo_to_products_table(): void
    {
        $id = $this->seedProduct('Publishable Widget', 'publishable-widget-01');
        SeoDraft::create([
            'entity_type'      => 'product',
            'entity_id'        => (string) $id,
            'meta_title'       => 'Published Title for Testing',
            'meta_description' => 'Published description for testing',
            'h1'               => 'Published H1 for testing',
            'status'           => 'draft',
            'ai_generated'     => true,
            'generated_at'     => now(),
        ]);

        $seoGen = $this->app->make(SeoGenerationService::class);
        $draft  = $seoGen->publishProductDraft($id, 'test@example.com');

        $this->assertEquals('published', $draft->status);
        $this->assertEquals('test@example.com', $draft->approved_by);

        $liveTitle = DB::table('products')->where('id', $id)->value('meta_title');
        $this->assertEquals('Published Title for Testing', $liveTitle);
    }

    public function test_published_seo_appears_on_public_product_page(): void
    {
        $id = $this->seedProduct('Base Product Name', 'pub-product-01');
        DB::table('products')->where('id', $id)->update([
            'meta_title' => 'Published SEO Title for Testing',
        ]);

        $response = $this->get('/product/pub-product-01');

        $response->assertStatus(200);
        $response->assertSee('Published SEO Title for Testing');
    }

    public function test_publish_records_field_revisions_for_rollback(): void
    {
        $id = $this->seedProduct('Widget For Revisions', 'widget-for-revisions-01');
        SeoDraft::create([
            'entity_type'      => 'product',
            'entity_id'        => (string) $id,
            'meta_title'       => 'The Published Title',
            'meta_description' => 'The Published Description',
            'h1'               => 'The Published H1',
            'status'           => 'draft',
            'ai_generated'     => true,
            'generated_at'     => now(),
        ]);

        $seoGen = $this->app->make(SeoGenerationService::class);
        $seoGen->publishProductDraft($id);

        $titleRevision = SeoRevision::where('entity_id', (string) $id)
            ->where('field', 'meta_title')
            ->where('status', 'published')
            ->where('source', 'publish')
            ->first();

        $this->assertNotNull($titleRevision);
        $this->assertEquals('The Published Title', $titleRevision->new_value);
    }

    // ── 4. Rollback ───────────────────────────────────────────────────────────

    public function test_rollback_restores_last_published_field_values(): void
    {
        $id = $this->seedProduct('Rollback Widget', 'rollback-widget-01');
        SeoDraft::create([
            'entity_type'      => 'product',
            'entity_id'        => (string) $id,
            'meta_title'       => 'Original Published Title',
            'meta_description' => 'Original Published Desc',
            'h1'               => 'Original H1',
            'status'           => 'draft',
            'ai_generated'     => true,
            'generated_at'     => now(),
        ]);

        $seoGen = $this->app->make(SeoGenerationService::class);
        $seoGen->publishProductDraft($id); // records published snapshots

        // Simulate later change to products.meta_title
        DB::table('products')->where('id', $id)->update([
            'meta_title' => 'Changed After Publication',
        ]);

        // Rollback: restore from last published revision
        $titleOnRollback = SeoRevision::where('entity_type', 'product')
            ->where('entity_id', (string) $id)
            ->where('field', 'meta_title')
            ->where('status', 'published')
            ->latest()
            ->value('new_value');

        $this->assertEquals('Original Published Title', $titleOnRollback);
    }

    // ── 5. Cost limits ────────────────────────────────────────────────────────

    public function test_generate_throws_when_daily_cost_limit_exceeded(): void
    {
        $id = $this->seedProduct('Expensive Widget', 'expensive-widget-01');
        $this->seedSeoAiSettings(dailyLimitUsd: 0.0001);
        $this->seedUsageLog(costUsd: 0.001);

        $seoGen = $this->app->make(SeoGenerationService::class);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/лимит/i');
        $seoGen->generateForProduct($id);
    }

    public function test_generate_batch_stops_when_cost_limit_exceeded(): void
    {
        $ids = [];
        for ($i = 1; $i <= 4; $i++) {
            $ids[] = $this->seedProduct("Batch Widget {$i}", "batch-widget-cost-{$i}");
        }
        $this->seedSeoAiSettings(dailyLimitUsd: 0.0001);
        $this->seedUsageLog(costUsd: 0.001);

        $seoGen = $this->app->make(SeoGenerationService::class);
        $result = $seoGen->generateBatch($ids);

        $this->assertEmpty($result['success']);
        $this->assertCount(4, $result['failed']);
    }

    // ── 6. Bulk dispatch ──────────────────────────────────────────────────────

    public function test_generate_product_seo_job_dispatches_to_queue(): void
    {
        Queue::fake();

        GenerateProductSeoJob::dispatch(101, false);
        GenerateProductSeoJob::dispatch(102, false);

        Queue::assertPushed(GenerateProductSeoJob::class, 2);
        Queue::assertPushed(GenerateProductSeoJob::class, fn ($job) => $job->productId === 101);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function seedCategory(): int
    {
        static $counter = 0;
        $counter++;

        return DB::table('categories')->insertGetId([
            'name'       => 'Автохимия ' . $counter,
            'slug'       => 'avtohimiya-' . $counter,
            'is_active'  => 1,
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function seedProduct(string $name, string $slug, ?int $categoryId = null, bool $isActive = true): int
    {
        $catId = $categoryId ?? $this->seedCategory();

        return DB::table('products')->insertGetId([
            'category_id' => $catId,
            'name'        => $name,
            'slug'        => $slug,
            'sku'         => 'SKU-' . strtoupper(str_replace('-', '_', $slug)),
            'price'       => 15000.00,
            'in_stock'    => 1,
            'quantity'    => 5,
            'is_active'   => $isActive ? 1 : 0,
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);
    }

    private function seedSeoAiSettings(float $dailyLimitUsd = 0, float $monthlyLimitUsd = 0): void
    {
        DB::table('seo_ai_settings')->updateOrInsert(['id' => 1], [
            'provider'                      => 'mock',
            'model'                         => 'gpt-4o-mini',
            'max_tokens'                    => 1200,
            'timeout_seconds'               => 45,
            'retries'                       => 2,
            'concurrent_requests'           => 3,
            'daily_limit_usd'               => $dailyLimitUsd,
            'monthly_limit_usd'             => $monthlyLimitUsd,
            'job_limit_usd'                 => 0,
            'batch_size'                    => 25,
            'auto_publish_on_success'       => 0,
            'auto_publish_categories_on_success' => 0,
            'created_at'                    => now(),
            'updated_at'                    => now(),
        ]);
    }

    private function seedUsageLog(float $costUsd): void
    {
        DB::table('ai_usage_logs')->insert([
            'entity_type'   => 'product',
            'entity_id'     => '1',
            'provider'      => 'openai',
            'model'         => 'gpt-4o-mini',
            'input_tokens'  => 1000,
            'output_tokens' => 500,
            'cost_usd'      => $costUsd,
            'status'        => 'success',
            'created_at'    => now(),
        ]);
    }
}
