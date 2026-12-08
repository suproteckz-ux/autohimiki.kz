<?php

namespace App\Jobs;

use App\Exceptions\BatchCancelledException;
use App\Exceptions\BudgetLimitException;
use App\Models\SeoDraft;
use App\Models\SeoGenerationBatch;
use App\Services\Seo\SeoGenerationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class GenerateProductSeoJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 2;
    public int $timeout = 300;

    public function __construct(
        public readonly int  $productId,
        public readonly bool $overwritePublished = false,
        public readonly ?int $batchId = null,
    ) {}

    public function handle(SeoGenerationService $seoGen): void
    {
        // Check for batch cancellation before doing any work
        if ($this->batchId) {
            $batchStatus = SeoGenerationBatch::where('id', $this->batchId)->value('status');
            if ($batchStatus === 'cancelled') {
                $this->updateBatch('skipped');
                return;
            }
            if ($batchStatus === 'paused') {
                $this->release(300);
                return;
            }
        }

        $existing = SeoDraft::forEntity('product', (string) $this->productId)->orderByDesc('created_at')->first();

        // Skip products with COMPLETE published SEO when not forced
        if (!$this->overwritePublished && $existing?->status === 'published' && $existing->isComplete()) {
            Log::info("GenerateProductSeoJob: skipped complete published SEO for product #{$this->productId}");
            $this->updateBatch('skipped');
            return;
        }

        $batchId     = $this->batchId;
        $cancelCheck = $batchId
            ? fn () => SeoGenerationBatch::where('id', $batchId)->value('status') === 'cancelled'
            : null;

        try {
            $seoGen->generateForProduct($this->productId, cancelCheck: $cancelCheck);
            $this->updateBatch('success');
            $this->updateBatchCost();
        } catch (BatchCancelledException) {
            Log::info("GenerateProductSeoJob: batch cancelled mid-generation for product #{$this->productId}");
            $this->updateBatch('skipped');
        } catch (BudgetLimitException) {
            Log::info("GenerateProductSeoJob: budget limit hit for product #{$this->productId}, re-queuing for tomorrow");
            $this->delete();
            static::dispatch($this->productId, $this->overwritePublished, $this->batchId)
                ->delay(now()->addDay()->startOfDay()->addMinutes(rand(1, 60)));
        } catch (\Throwable $e) {
            Log::error("GenerateProductSeoJob failed: product #{$this->productId}", ['error' => $e->getMessage()]);
            $this->updateBatch('error');
            $this->fail($e);
        }
    }

    public function uniqueId(): string
    {
        return 'seo-generate-product-' . $this->productId;
    }

    private function updateBatch(string $result): void
    {
        if (!$this->batchId) return;
        try {
            $batch = SeoGenerationBatch::find($this->batchId);
            if (!$batch) return;
            match ($result) {
                'success' => $batch->incrementSuccess(),
                'skipped' => $batch->incrementSkipped(),
                default   => $batch->incrementError(),
            };
        } catch (\Throwable) {}
    }

    private function updateBatchCost(): void
    {
        if (!$this->batchId) return;
        try {
            $cost = DB::table('ai_usage_logs')
                ->where('entity_type', 'product')
                ->where('entity_id', (string) $this->productId)
                ->where('status', 'success')
                ->where('created_at', '>=', now()->subMinutes(5))
                ->orderByDesc('created_at')
                ->value('cost_usd') ?? 0;
            if ($cost > 0) {
                SeoGenerationBatch::where('id', $this->batchId)
                    ->increment('actual_cost_usd', (float) $cost);
            }
        } catch (\Throwable) {}
    }
}
