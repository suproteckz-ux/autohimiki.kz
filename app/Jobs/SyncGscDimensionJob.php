<?php

namespace App\Jobs;

use App\Models\GscSetting;
use App\Services\Gsc\GscSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

// $timeout=280 must stay below config queue.connections.database.retry_after (360).
// ShouldBeUnique prevents dispatching a second job while this one is in the queue or running.
class SyncGscDimensionJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 1;
    public int $timeout = 280;

    /**
     * @param  string $dim    One of: page, query, page_query
     * @param  int    $months History depth (1–16)
     * @param  bool   $resume Whether to resume from checkpoint if one exists
     */
    public function __construct(
        public readonly int    $settingId,
        public readonly string $dim,
        public readonly int    $months = 16,
        public readonly bool   $resume = true,
    ) {}

    public function handle(GscSyncService $sync): void
    {
        $setting = GscSetting::find($this->settingId);
        if (!$setting) {
            Log::warning("SyncGscDimensionJob: setting #{$this->settingId} not found");
            return;
        }

        $log = $sync->runDimensionSync($setting, $this->dim, $this->months, $this->resume);

        if (!$log) {
            Log::warning("SyncGscDimensionJob: dim={$this->dim} not supported as standalone (use initial sync for daily/country/device)");
            return;
        }

        if ($log->status !== 'completed') {
            Log::error("SyncGscDimensionJob ({$this->dim}): failed", ['error' => $log->error_message]);
            $this->fail(new \RuntimeException($log->error_message ?? "GSC {$this->dim} sync failed"));
        }
    }

    public function uniqueId(): string
    {
        return "gsc-dim-{$this->settingId}-{$this->dim}";
    }
}
