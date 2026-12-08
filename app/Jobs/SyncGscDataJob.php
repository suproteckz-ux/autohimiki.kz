<?php

namespace App\Jobs;

use App\Models\GscSetting;
use App\Services\Gsc\GscSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class SyncGscDataJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 1;
    public int $timeout = 600;

    public function __construct(
        public readonly int    $settingId,
        public readonly string $type = 'incremental', // 'incremental' | 'initial'
    ) {}

    public function handle(GscSyncService $sync): void
    {
        $setting = GscSetting::find($this->settingId);
        if (!$setting) {
            Log::warning("SyncGscDataJob: setting #{$this->settingId} not found");
            return;
        }

        if ($this->type === 'initial') {
            $log = $sync->runPageStatsSync(
                setting:  $setting,
                months:   16,
                pageSize: 1000,
                resume:   true,
            );
        } else {
            $log = $sync->runIncrementalSync($setting);
        }

        if ($log->status !== 'completed') {
            Log::error("SyncGscDataJob ({$this->type}): failed", ['error' => $log->error_message]);
            $this->fail(new \RuntimeException($log->error_message ?? 'GSC sync failed'));
        }
    }

    public function uniqueId(): string
    {
        return "gsc-sync-{$this->settingId}-{$this->type}";
    }
}
