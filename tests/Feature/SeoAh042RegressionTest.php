<?php

namespace Tests\Feature;

use App\Exceptions\BudgetLimitException;
use App\Jobs\GenerateProductSeoJob;
use App\Models\AutopilotSetting;
use App\Models\SeoDraft;
use App\Models\SeoAiSetting;
use App\Services\Seo\MockSeoAiProvider;
use App\Services\Seo\SeoAiProvider;
use App\Services\Seo\SeoGenerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Regression tests for AH-SEO-04.2 — Unified automation control.
 *
 *   §2  Main switch (is_enabled gate)
 *   §3  Publish policy (unified auto_publish)
 *   §4  Budget protection (require positive budget for auto; monthly no-retry)
 *   §5  Deduplication (recent drafts, incomplete SEO fields)
 *   §6  Daily cap (Cache counter across scheduler re-runs)
 */
class SeoAh042RegressionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->bind(SeoAiProvider::class, fn () => new MockSeoAiProvider());
        Cache::flush();
    }

    // ══════════════════════════════════════════════════════════════════
    // §2 — Main switch (is_enabled)
    // ══════════════════════════════════════════════════════════════════

    public function test_auto_job_is_deleted_when_autopilot_disabled(): void
    {
        Queue::fake();
        AutopilotSetting::current()->update(['is_enabled' => false]);

        $catId = $this->seedCategory();
        $pid   = $this->seedProduct($catId);

        $job = new GenerateProductSeoJob($pid, overwritePublished: false, source: 'auto');
        app(SeoGenerationService::class); // warm DI
        $job->handle(app(SeoGenerationService::class));

        // Job should have called $this->delete() — no draft created
        $this->assertNull(
            SeoDraft::where('entity_type', 'product')->where('entity_id', (string) $pid)->first(),
            'Auto job must not generate a draft when autopilot is disabled'
        );
    }

    public function test_manual_job_runs_when_autopilot_disabled(): void
    {
        $this->seedSeoAiSettings(dailyBudget: 10.0);
        AutopilotSetting::current()->update(['is_enabled' => false]);

        $catId = $this->seedCategory();
        $pid   = $this->seedProduct($catId);

        $job = new GenerateProductSeoJob($pid, overwritePublished: false, source: 'manual');
        $job->handle(app(SeoGenerationService::class));

        $this->assertNotNull(
            SeoDraft::where('entity_type', 'product')->where('entity_id', (string) $pid)->first(),
            'Manual job must generate a draft even when autopilot is disabled'
        );
    }

    public function test_seed_command_skips_when_autopilot_disabled(): void
    {
        Queue::fake();
        AutopilotSetting::current()->update(['is_enabled' => false]);

        $catId = $this->seedCategory();
        $this->seedProduct($catId, metaTitle: null);

        $this->artisan('seo:seed-new-products')
            ->expectsOutputToContain('is_enabled = false')
            ->assertSuccessful();

        Queue::assertNothingPushed();
    }

    public function test_autopilot_disabled_after_dispatch_drops_job_before_ai_call(): void
    {
        $this->seedSeoAiSettings(dailyBudget: 10.0);
        AutopilotSetting::current()->update(['is_enabled' => true]);

        $catId = $this->seedCategory();
        $pid   = $this->seedProduct($catId);

        // Autopilot is disabled AFTER the job was dispatched (simulates runtime toggle)
        AutopilotSetting::current()->update(['is_enabled' => false]);

        $job = new GenerateProductSeoJob($pid, source: 'auto');
        $job->handle(app(SeoGenerationService::class));

        $this->assertNull(
            SeoDraft::where('entity_type', 'product')->where('entity_id', (string) $pid)->first(),
            'Job must check is_enabled at execution time, not just at dispatch time'
        );
    }

    // ══════════════════════════════════════════════════════════════════
    // §3 — Publish policy
    // ══════════════════════════════════════════════════════════════════

    public function test_auto_job_creates_draft_when_auto_publish_false(): void
    {
        $this->seedSeoAiSettings(dailyBudget: 10.0, autoPublishOnSuccess: false);
        AutopilotSetting::current()->update(['is_enabled' => true, 'auto_publish' => false]);

        $catId = $this->seedCategory();
        $pid   = $this->seedProduct($catId);

        $job = new GenerateProductSeoJob($pid, source: 'auto');
        $job->handle(app(SeoGenerationService::class));

        $draft = SeoDraft::where('entity_type', 'product')->where('entity_id', (string) $pid)->first();
        $this->assertNotNull($draft);
        $this->assertEquals('draft', $draft->status,
            'Auto job must produce a draft when auto_publish=false');
    }

    public function test_auto_publish_requires_both_flags(): void
    {
        // AP publish=true but SeoAiSetting::auto_publish_on_success=false → draft only
        $this->seedSeoAiSettings(dailyBudget: 10.0, autoPublishOnSuccess: false);
        AutopilotSetting::current()->update(['is_enabled' => true, 'auto_publish' => true]);

        $catId = $this->seedCategory();
        $pid   = $this->seedProduct($catId);

        $job = new GenerateProductSeoJob($pid, source: 'auto');
        $job->handle(app(SeoGenerationService::class));

        $draft = SeoDraft::where('entity_type', 'product')->where('entity_id', (string) $pid)->first();
        $this->assertEquals('draft', $draft->status,
            'Auto publish must be blocked if SeoAiSetting::auto_publish_on_success=false');
    }

    public function test_auto_publish_disabled_after_dispatch_prevents_publication(): void
    {
        $this->seedSeoAiSettings(dailyBudget: 10.0, autoPublishOnSuccess: true);
        AutopilotSetting::current()->update(['is_enabled' => true, 'auto_publish' => true]);

        $catId = $this->seedCategory();
        $pid   = $this->seedProduct($catId);

        // Disable auto_publish AFTER job was dispatched
        AutopilotSetting::current()->update(['auto_publish' => false]);

        $job = new GenerateProductSeoJob($pid, source: 'auto');
        $job->handle(app(SeoGenerationService::class));

        $draft = SeoDraft::where('entity_type', 'product')->where('entity_id', (string) $pid)->first();
        $this->assertEquals('draft', $draft->status,
            'Publish permission is checked at execution time (not dispatch time)');
    }

    public function test_manual_job_uses_only_seo_ai_setting_for_publish(): void
    {
        // Manual source: SeoAiSetting::auto_publish_on_success=false → draft,
        // regardless of AutopilotSetting::auto_publish value
        $this->seedSeoAiSettings(dailyBudget: 10.0, autoPublishOnSuccess: false);
        AutopilotSetting::current()->update(['is_enabled' => false, 'auto_publish' => true]);

        $catId = $this->seedCategory();
        $pid   = $this->seedProduct($catId);

        $job = new GenerateProductSeoJob($pid, source: 'manual');
        $job->handle(app(SeoGenerationService::class));

        $draft = SeoDraft::where('entity_type', 'product')->where('entity_id', (string) $pid)->first();
        $this->assertNotNull($draft);
        $this->assertEquals('draft', $draft->status,
            'Manual source: publish gated only on SeoAiSetting::auto_publish_on_success');
    }

    // ══════════════════════════════════════════════════════════════════
    // §4 — Budget protection
    // ══════════════════════════════════════════════════════════════════

    public function test_auto_seed_command_skips_when_no_budget_configured(): void
    {
        Queue::fake();
        $this->seedSeoAiSettings(dailyBudget: 0, monthlyBudget: 0);
        AutopilotSetting::current()->update([
            'is_enabled'         => true,
            'daily_budget_usd'   => null,
            'monthly_budget_usd' => null,
        ]);

        $catId = $this->seedCategory();
        $this->seedProduct($catId, metaTitle: null);

        $this->artisan('seo:seed-new-products')
            ->expectsOutputToContain('no positive AI budget')
            ->assertSuccessful();

        Queue::assertNothingPushed();
    }

    public function test_auto_generation_service_throws_unconfigured_when_no_budget(): void
    {
        $this->seedSeoAiSettings(dailyBudget: 0, monthlyBudget: 0);
        AutopilotSetting::current()->update([
            'is_enabled'         => true,
            'daily_budget_usd'   => null,
            'monthly_budget_usd' => null,
        ]);

        $catId = $this->seedCategory();
        $pid   = $this->seedProduct($catId);

        $this->expectException(BudgetLimitException::class);
        $svc = app(SeoGenerationService::class);

        try {
            $svc->generateForProduct($pid, source: 'auto');
        } catch (BudgetLimitException $e) {
            $this->assertEquals('unconfigured', $e->period,
                'Budget exception period must be "unconfigured" when no budget is set for auto');
            throw $e;
        }
    }

    public function test_monthly_budget_exhaustion_does_not_requeue_job(): void
    {
        Queue::fake();

        $catId = $this->seedCategory();
        $pid   = $this->seedProduct($catId);

        // Inject BudgetLimitException with period='monthly' via mock service
        $mockSvc = $this->createMock(SeoGenerationService::class);
        $mockSvc->method('generateForProduct')
            ->willThrowException(new BudgetLimitException('Месячный лимит', 'monthly'));

        $this->app->instance(SeoGenerationService::class, $mockSvc);

        $job = new GenerateProductSeoJob($pid, source: 'auto');
        $job->handle($mockSvc);

        // Job deleted itself, no new dispatch
        Queue::assertNothingPushed();
    }

    public function test_daily_budget_exhaustion_without_configured_budget_drops_auto_job(): void
    {
        Queue::fake();

        $this->seedSeoAiSettings(dailyBudget: 0, monthlyBudget: 0);
        AutopilotSetting::current()->update(['daily_budget_usd' => null, 'monthly_budget_usd' => null]);

        $catId = $this->seedCategory();
        $pid   = $this->seedProduct($catId);

        $mockSvc = $this->createMock(SeoGenerationService::class);
        $mockSvc->method('generateForProduct')
            ->willThrowException(new BudgetLimitException('Дневной лимит', 'daily'));

        $this->app->instance(SeoGenerationService::class, $mockSvc);

        $job = new GenerateProductSeoJob($pid, source: 'auto');
        $job->handle($mockSvc);

        Queue::assertNothingPushed();
    }

    public function test_daily_budget_exhaustion_with_configured_budget_requeues_auto_job(): void
    {
        Queue::fake();

        $this->seedSeoAiSettings(dailyBudget: 5.0, monthlyBudget: 0);
        AutopilotSetting::current()->update(['is_enabled' => true, 'daily_budget_usd' => 5.0]);

        $catId = $this->seedCategory();
        $pid   = $this->seedProduct($catId);

        $mockSvc = $this->createMock(SeoGenerationService::class);
        $mockSvc->method('generateForProduct')
            ->willThrowException(new BudgetLimitException('Дневной лимит', 'daily'));

        $this->app->instance(SeoGenerationService::class, $mockSvc);

        $job = new GenerateProductSeoJob($pid, source: 'auto');
        $job->handle($mockSvc);

        Queue::assertPushed(GenerateProductSeoJob::class,
            fn ($j) => $j->productId === $pid,
            'Auto job must be re-queued for tomorrow when daily budget is configured and daily cap is hit'
        );
    }

    public function test_source_is_saved_to_seo_draft(): void
    {
        $this->seedSeoAiSettings(dailyBudget: 10.0);
        AutopilotSetting::current()->update(['is_enabled' => true]);

        $catId = $this->seedCategory();
        $pid   = $this->seedProduct($catId);

        $job = new GenerateProductSeoJob($pid, source: 'auto');
        $job->handle(app(SeoGenerationService::class));

        $draft = SeoDraft::where('entity_type', 'product')->where('entity_id', (string) $pid)->first();
        $this->assertEquals('auto', $draft->source,
            'GenerateProductSeoJob must persist source to seo_drafts.source');
    }

    // ══════════════════════════════════════════════════════════════════
    // §5 — Deduplication
    // ══════════════════════════════════════════════════════════════════

    public function test_auto_job_skips_product_with_recent_pending_draft(): void
    {
        Queue::fake();
        $this->seedSeoAiSettings(dailyBudget: 10.0);
        AutopilotSetting::current()->update(['is_enabled' => true]);

        $catId = $this->seedCategory();
        $pid   = $this->seedProduct($catId);

        // Plant a fresh pending draft (< 24 h old)
        SeoDraft::create([
            'entity_type'  => 'product',
            'entity_id'    => (string) $pid,
            'meta_title'   => null,
            'status'       => 'pending',
            'ai_generated' => true,
            'source'       => 'auto',
            'generated_at' => now()->subMinutes(30),
        ]);

        $mockSvc = $this->createMock(SeoGenerationService::class);
        $mockSvc->expects($this->never())->method('generateForProduct');
        $this->app->instance(SeoGenerationService::class, $mockSvc);

        $job = new GenerateProductSeoJob($pid, source: 'auto');
        $job->handle($mockSvc);
    }

    public function test_seed_command_excludes_products_with_recent_drafts(): void
    {
        Queue::fake();
        $this->seedSeoAiSettings(dailyBudget: 10.0);
        AutopilotSetting::current()->update(['is_enabled' => true, 'max_pages_per_day' => 50]);

        $catId = $this->seedCategory();

        // Product with no meta_title AND a fresh draft → must be excluded
        $pidWithDraft = $this->seedProduct($catId, metaTitle: null);
        SeoDraft::create([
            'entity_type'  => 'product',
            'entity_id'    => (string) $pidWithDraft,
            'meta_title'   => null,
            'status'       => 'pending',
            'ai_generated' => true,
            'source'       => 'auto',
            'generated_at' => now()->subMinutes(10),
        ]);

        // Product with no meta_title and no draft → must be dispatched
        $pidNoDraft = $this->seedProduct($catId, metaTitle: null);

        $this->artisan('seo:seed-new-products')->assertSuccessful();

        Queue::assertPushed(GenerateProductSeoJob::class, 1);
        Queue::assertPushed(GenerateProductSeoJob::class,
            fn ($j) => $j->productId === $pidNoDraft
        );
    }

    public function test_seed_command_includes_products_with_incomplete_seo(): void
    {
        Queue::fake();
        $this->seedSeoAiSettings(dailyBudget: 10.0);
        AutopilotSetting::current()->update(['is_enabled' => true, 'max_pages_per_day' => 50]);

        $catId = $this->seedCategory();

        // Has meta_title but missing h1 → incomplete → must be dispatched
        $pid = DB::table('products')->insertGetId([
            'category_id'      => $catId,
            'name'             => 'Product With Partial SEO',
            'slug'             => 'partial-seo-test-01',
            'sku'              => 'PARTIAL-01',
            'price'            => 1000.00,
            'in_stock'         => 1,
            'quantity'         => 3,
            'is_active'        => 1,
            'meta_title'       => 'Existing Title',
            'meta_description' => 'Existing description',
            'h1'               => null,  // <-- incomplete
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);

        $this->artisan('seo:seed-new-products')->assertSuccessful();

        Queue::assertPushed(GenerateProductSeoJob::class,
            fn ($j) => $j->productId === $pid,
            'Product with incomplete SEO (missing h1) must be dispatched'
        );
    }

    // ══════════════════════════════════════════════════════════════════
    // §6 — Daily cap
    // ══════════════════════════════════════════════════════════════════

    public function test_seed_command_respects_daily_cap_on_rerun(): void
    {
        Queue::fake();
        $this->seedSeoAiSettings(dailyBudget: 10.0);
        AutopilotSetting::current()->update([
            'is_enabled'       => true,
            'max_pages_per_day' => 3,
        ]);

        $catId = $this->seedCategory();
        for ($i = 1; $i <= 5; $i++) {
            $this->seedProduct($catId, metaTitle: null, slug: "cap-test-{$i}");
        }

        // First run: dispatches up to 3
        $this->artisan('seo:seed-new-products', ['--limit' => 10])->assertSuccessful();
        Queue::assertPushed(GenerateProductSeoJob::class, 3);

        Queue::fake(); // reset

        // Second run same day: cap already reached → 0 dispatched
        $this->artisan('seo:seed-new-products', ['--limit' => 10])
            ->expectsOutputToContain('daily limit reached')
            ->assertSuccessful();

        Queue::assertNothingPushed();
    }

    public function test_seed_command_dispatches_with_auto_source(): void
    {
        Queue::fake();
        $this->seedSeoAiSettings(dailyBudget: 10.0);
        AutopilotSetting::current()->update(['is_enabled' => true, 'max_pages_per_day' => 50]);

        $catId = $this->seedCategory();
        $this->seedProduct($catId, metaTitle: null);

        $this->artisan('seo:seed-new-products')->assertSuccessful();

        Queue::assertPushed(GenerateProductSeoJob::class,
            fn ($j) => $j->source === 'auto',
            'seo:seed-new-products must dispatch jobs with source=auto'
        );
    }

    public function test_seed_dry_run_does_not_update_daily_counter(): void
    {
        $this->seedSeoAiSettings(dailyBudget: 10.0);
        AutopilotSetting::current()->update(['is_enabled' => true, 'max_pages_per_day' => 50]);

        $catId = $this->seedCategory();
        $this->seedProduct($catId, metaTitle: null);

        $key = 'seo:seed:dispatched:' . today()->format('Y-m-d');
        $this->assertEquals(0, (int) Cache::get($key, 0));

        $this->artisan('seo:seed-new-products', ['--dry-run' => true])->assertSuccessful();

        $this->assertEquals(0, (int) Cache::get($key, 0),
            'Dry-run must not increment the daily counter');
    }

    // ══════════════════════════════════════════════════════════════════
    // Helpers
    // ══════════════════════════════════════════════════════════════════

    private function seedCategory(): int
    {
        static $n = 0;
        $n++;
        return DB::table('categories')->insertGetId([
            'name'       => 'Ah042 Test Category ' . $n,
            'slug'       => 'ah042-test-cat-' . $n,
            'is_active'  => 1,
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function seedProduct(
        int     $catId,
        ?string $metaTitle = 'Existing Title',
        string  $slug = '',
    ): int {
        static $n = 0;
        $n++;
        $slug = $slug ?: 'ah042-product-' . $n;

        return DB::table('products')->insertGetId([
            'category_id'  => $catId,
            'name'         => 'Ah042 Product ' . $n,
            'slug'         => $slug,
            'sku'          => 'AH042-' . $n,
            'price'        => 1000.00,
            'in_stock'     => 1,
            'quantity'     => 5,
            'is_active'    => 1,
            'meta_title'   => $metaTitle,
            'created_at'   => now(),
            'updated_at'   => now(),
        ]);
    }

    private function seedSeoAiSettings(
        float $dailyBudget = 0.0,
        float $monthlyBudget = 0.0,
        bool  $autoPublishOnSuccess = false,
    ): void {
        DB::table('seo_ai_settings')->updateOrInsert(['id' => 1], [
            'provider'            => 'mock',
            'model'               => 'gpt-4o-mini',
            'max_tokens'          => 1200,
            'timeout_seconds'     => 45,
            'retries'             => 1,
            'concurrent_requests' => 1,
            'daily_limit_usd'     => $dailyBudget,
            'monthly_limit_usd'   => $monthlyBudget,
            'job_limit_usd'       => 0,
            'batch_size'          => 25,
            'auto_publish_on_success'            => $autoPublishOnSuccess,
            'auto_publish_categories_on_success' => false,
            'created_at'          => now(),
            'updated_at'          => now(),
        ]);
    }
}
