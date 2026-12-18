<?php

namespace App\Console\Commands;

use App\Jobs\GenerateProductSeoJob;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Find active products with missing SEO fields and dispatch GenerateProductSeoJob
 * for each one. Respects existing batch generation infrastructure:
 *   - GenerateProductSeoJob::uniqueId() deduplicates jobs already in queue.
 *   - Budget limits (BudgetLimitException) are handled inside the job (delay to next day).
 *   - Products with a published, complete SEO draft are skipped by the job itself.
 *   - In-stock products are listed first (priority within the batch).
 */
class SeoSeedNewProducts extends Command
{
    protected $signature   = 'seo:seed-new-products
                              {--limit=50   : Max products to dispatch per run}
                              {--dry-run    : List products without dispatching}';

    protected $description = 'Dispatch GenerateProductSeoJob for active products with missing SEO (meta_title empty)';

    public function handle(): int
    {
        $limit  = max(1, (int) $this->option('limit'));
        $dryRun = (bool) $this->option('dry-run');

        // Find active products with no AI-generated SEO title yet.
        // Sort by in_stock DESC so in-stock products are processed first.
        $products = DB::table('products')
            ->where('is_active', true)
            ->where(function ($q) {
                $q->whereNull('meta_title')
                  ->orWhere('meta_title', '');
            })
            ->orderByDesc('in_stock')
            ->orderByDesc('id')
            ->limit($limit)
            ->pluck('id');

        if ($products->isEmpty()) {
            $this->info('No products with missing SEO found.');
            return self::SUCCESS;
        }

        $dispatched = 0;

        foreach ($products as $productId) {
            if ($dryRun) {
                $this->line("[dry-run] Would dispatch GenerateProductSeoJob for product #{$productId}");
                $dispatched++;
                continue;
            }

            GenerateProductSeoJob::dispatch((int) $productId, overwritePublished: false);
            $dispatched++;
        }

        $verb = $dryRun ? 'would dispatch' : 'dispatched';
        $this->info("seo:seed-new-products: {$verb} {$dispatched} job(s) for products with missing SEO.");

        if (!$dryRun && $dispatched > 0) {
            Log::info("seo:seed-new-products: dispatched {$dispatched} SEO generation job(s)");
        }

        return self::SUCCESS;
    }
}
