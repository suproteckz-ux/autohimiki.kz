<?php

namespace App\Console\Commands;

use App\Jobs\SyncGscDimensionJob;
use App\Models\GscSetting;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Enqueue per-dimension recovery jobs without waiting for them to finish.
 * This command completes in < 2 seconds and is safe to run via Plesk HTTP.
 * The actual import runs in the background via the queue worker.
 *
 * Usage:
 *   php artisan gsc:enqueue-recovery                      # auto-detect empty dims
 *   php artisan gsc:enqueue-recovery --dim=page_query     # one specific dim
 *   php artisan gsc:enqueue-recovery --months=3           # limit history depth
 *   php artisan gsc:enqueue-recovery --reset-ckpt         # start from scratch (ignore checkpoint)
 *   php artisan gsc:enqueue-recovery --dry-run            # show what would be queued
 */
class GscEnqueueRecovery extends Command
{
    protected $signature = 'gsc:enqueue-recovery
                            {--setting-id=  : ID of gsc_settings row (default: active)}
                            {--dim=         : One of: page, query, page_query}
                            {--months=16    : History depth in months (1–16)}
                            {--reset-ckpt   : Ignore existing checkpoint, start from beginning}
                            {--dry-run      : Show what would be queued without dispatching}';

    protected $description = 'Dispatch per-dimension GSC recovery jobs to the queue (returns immediately)';

    private array $standaloneDims = ['page', 'query', 'page_query'];

    private array $tables = [
        'page'       => 'gsc_page_stats',
        'query'      => 'gsc_query_stats',
        'page_query' => 'gsc_page_query_stats',
    ];

    public function handle(): int
    {
        $settingId = $this->option('setting-id');
        $dimFilter = $this->option('dim');
        $months    = max(1, min(16, (int) $this->option('months')));
        $resetCkpt = (bool) $this->option('reset-ckpt');
        $dryRun    = (bool) $this->option('dry-run');
        $resume    = !$resetCkpt;

        $setting = $settingId ? GscSetting::find($settingId) : GscSetting::active();
        if (!$setting) {
            $this->error('GSC setting не найден.');
            return self::FAILURE;
        }

        $this->info("GSC Setting : #{$setting->id} — {$setting->site_url}");

        // Determine which dims to enqueue
        if ($dimFilter) {
            if (!in_array($dimFilter, $this->standaloneDims, true)) {
                $this->error("dim must be one of: " . implode(', ', $this->standaloneDims));
                $this->warn("daily/country/device require a full sync (gsc:sync-incremental).");
                return self::FAILURE;
            }
            $targets = [$dimFilter];
        } else {
            // Auto-detect: only enqueue dims with 0 rows
            $targets = [];
            foreach ($this->tables as $dim => $table) {
                try {
                    $count = DB::table($table)->where('gsc_setting_id', $setting->id)->count();
                } catch (\Throwable) {
                    $count = 0;
                }
                if ($count === 0) {
                    $targets[] = $dim;
                } else {
                    $this->line("  {$dim}: {$count} rows — skipping");
                }
            }
        }

        if (empty($targets)) {
            $this->info('No empty dimensions found. Use --dim to force a specific one.');
            return self::SUCCESS;
        }

        $this->line('');
        $this->line('Dims to enqueue: ' . implode(', ', $targets));
        $this->line("months={$months}, resume=" . ($resume ? 'yes' : 'no (--reset-ckpt)'));

        if ($dryRun) {
            $this->warn('DRY RUN — no jobs dispatched.');
            return self::SUCCESS;
        }

        foreach ($targets as $dim) {
            SyncGscDimensionJob::dispatch($setting->id, $dim, $months, $resume);
            $this->info("  Queued: gsc-dim-{$setting->id}-{$dim}");
        }

        $this->line('');
        $this->info('Done. Jobs are in the queue — the worker will process them.');
        $this->line('Monitor progress: php artisan gsc:diagnose');
        $this->line('View logs:        php artisan queue:work --once  (or check gsc_sync_logs)');

        return self::SUCCESS;
    }
}
