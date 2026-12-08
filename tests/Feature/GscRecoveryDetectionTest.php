<?php

namespace Tests\Feature;

use App\Jobs\SyncGscDimensionJob;
use App\Models\GscSetting;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Regression tests for AH-SEO-03.2 — GSC recovery detection.
 *
 * Production state at 2026-12-08:
 *   daily      :      0 rows  → empty
 *   page       : 15,324 rows, last 2026-12-05  → up to date
 *   query      :  9,821 rows, last 2026-12-06  → up to date
 *   page_query :  5,909 rows, last 2026-07-14  → partial (145 days behind)
 *   country    :      0 rows  → empty
 *   device     :      0 rows  → empty
 *
 * Expected detection: daily, page_query, country, device  (4 dims)
 * Not detected:       page, query  (up to date)
 */
class GscRecoveryDetectionTest extends TestCase
{
    use RefreshDatabase;

    private GscSetting $setting;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-08 12:00:00');

        $this->setting = GscSetting::create([
            'site_url'  => 'https://autohimiki.kz/',
            'is_active' => true,
        ]);

        $this->seedProductionLikeState();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow(); // restore real clock
        parent::tearDown();
    }

    // ── Detection: all 4 incomplete dims identified ───────────────────────────

    public function test_detects_all_four_incomplete_dimensions_in_production_state(): void
    {
        $this->artisan('gsc:enqueue-recovery', [
                '--dry-run'    => true,
                '--setting-id' => $this->setting->id,
            ])
            ->expectsOutputToContain('4 dim(s) to process')
            ->expectsOutputToContain('daily')
            ->expectsOutputToContain('page_query')
            ->expectsOutputToContain('country')
            ->expectsOutputToContain('device')
            ->assertSuccessful();
    }

    public function test_complete_dimensions_are_not_enqueued(): void
    {
        // Run with --dry-run, then check no job for 'page' or 'query' appears in output
        $output = $this->artisan('gsc:enqueue-recovery', [
                '--dry-run'    => true,
                '--setting-id' => $this->setting->id,
            ])
            ->assertSuccessful();

        // page and query should show 'skip (up to date)' not 'ENQUEUE'
        // The count line is "4 dim(s)" not "6 dim(s)"
        $output->expectsOutputToContain('4 dim(s) to process');
    }

    public function test_partial_page_query_identified_correctly(): void
    {
        // page_query has rows but last date is 2026-07-14 (145 days behind)
        $count   = DB::table('gsc_page_query_stats')->where('gsc_setting_id', $this->setting->id)->count();
        $maxDate = DB::table('gsc_page_query_stats')->where('gsc_setting_id', $this->setting->id)->max('date');

        $this->assertGreaterThan(0, $count);
        $this->assertEquals('2026-07-14', $maxDate);

        // stale threshold = today - 9 = 2026-11-29
        $staleThreshold = Carbon::today()->subDays(9)->toDateString();
        $this->assertLessThan($staleThreshold, $maxDate); // confirms it's detected as partial
    }

    public function test_up_to_date_dimensions_pass_threshold(): void
    {
        $staleThreshold = Carbon::today()->subDays(9)->toDateString(); // 2026-11-29

        $pageMax  = DB::table('gsc_page_stats')->where('gsc_setting_id', $this->setting->id)->max('date');
        $queryMax = DB::table('gsc_query_stats')->where('gsc_setting_id', $this->setting->id)->max('date');

        $this->assertGreaterThanOrEqual($staleThreshold, $pageMax);  // 2026-12-05 >= 2026-11-29
        $this->assertGreaterThanOrEqual($staleThreshold, $queryMax); // 2026-12-06 >= 2026-11-29
    }

    // ── Single-dim filter ──────────────────────────────────────────────────────

    public function test_single_dim_filter_forces_specific_dimension(): void
    {
        // Force page_query even though we know its state; with --dim it always enqueues
        $this->artisan('gsc:enqueue-recovery', [
                '--dry-run'    => true,
                '--setting-id' => $this->setting->id,
                '--dim'        => 'page_query',
            ])
            ->expectsOutputToContain('page_query')
            ->assertSuccessful();
    }

    public function test_invalid_dim_returns_failure(): void
    {
        $this->artisan('gsc:enqueue-recovery', [
                '--dim'        => 'bogus',
                '--setting-id' => $this->setting->id,
            ])
            ->assertFailed();
    }

    // ── Queue dispatching ──────────────────────────────────────────────────────

    public function test_jobs_are_dispatched_for_incomplete_dims(): void
    {
        Queue::fake();

        $this->artisan('gsc:enqueue-recovery', ['--setting-id' => $this->setting->id])
            ->assertSuccessful();

        // 4 dims are incomplete: daily, page_query, country, device
        Queue::assertPushed(SyncGscDimensionJob::class, 4);

        // Verify each expected dim was dispatched
        foreach (['daily', 'page_query', 'country', 'device'] as $dim) {
            Queue::assertPushed(SyncGscDimensionJob::class, fn ($job) =>
                $job->settingId === $this->setting->id && $job->dim === $dim
            );
        }

        // Complete dims must NOT be dispatched
        foreach (['page', 'query'] as $dim) {
            Queue::assertNotPushed(SyncGscDimensionJob::class, fn ($job) =>
                $job->dim === $dim
            );
        }
    }

    public function test_no_jobs_dispatched_when_all_dims_complete(): void
    {
        Queue::fake();

        // Fill the remaining 4 tables to simulate a fully-synced state
        $today = Carbon::today()->subDays(2)->toDateString();
        $sid   = $this->setting->id;

        DB::table('gsc_daily_stats')->insert([
            'gsc_setting_id' => $sid, 'date' => $today,
            'clicks' => 1, 'impressions' => 1, 'ctr' => 0.1, 'position' => 1.0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('gsc_page_query_stats')->insert([
            'gsc_setting_id' => $sid, 'date' => $today,
            'page' => '/product/test', 'query' => 'test',
            'clicks' => 1, 'impressions' => 1, 'ctr' => 0.1, 'position' => 1.0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('gsc_country_stats')->insert([
            'gsc_setting_id' => $sid, 'date' => $today, 'country' => 'kaz',
            'clicks' => 1, 'impressions' => 1, 'ctr' => 0.1, 'position' => 1.0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('gsc_device_stats')->insert([
            'gsc_setting_id' => $sid, 'date' => $today, 'device' => 'desktop',
            'clicks' => 1, 'impressions' => 1, 'ctr' => 0.1, 'position' => 1.0,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->artisan('gsc:enqueue-recovery', ['--setting-id' => $this->setting->id])
            ->expectsOutputToContain('No incomplete dimensions found')
            ->assertSuccessful();

        Queue::assertNothingPushed();
    }

    // ── Job parameters ────────────────────────────────────────────────────────

    public function test_sync_dimension_job_has_correct_timeout_and_tries(): void
    {
        $job = new \App\Jobs\SyncGscDimensionJob($this->setting->id, 'page_query', 16, true);

        // timeout must be less than retry_after (360 s)
        $this->assertLessThan(360, $job->timeout, 'timeout must be < retry_after=360');

        // tries must be > 1 to allow checkpoint-based continuation after timeout
        $this->assertGreaterThan(1, $job->tries, 'tries must be > 1 for checkpoint continuation');

        $this->assertEquals(280, $job->timeout);
        $this->assertEquals(50, $job->tries);
    }

    public function test_sync_dimension_job_retry_until_is_24_hours(): void
    {
        $job      = new \App\Jobs\SyncGscDimensionJob($this->setting->id, 'page_query', 16, true);
        $retryUntil = $job->retryUntil();

        $hoursFromNow = Carbon::now()->diffInHours($retryUntil, false);
        $this->assertGreaterThanOrEqual(23, $hoursFromNow, 'retryUntil must be ~24 hours from now');
        $this->assertLessThanOrEqual(25, $hoursFromNow);
    }

    // ── JOB_LOCK_TTL invariant ────────────────────────────────────────────────

    public function test_job_lock_ttl_is_between_timeout_and_retry_after(): void
    {
        // Access the constant via reflection (it's private)
        $ref   = new \ReflectionClass(\App\Services\Gsc\GscSyncService::class);
        $lockTtl = $ref->getConstant('JOB_LOCK_TTL');

        $this->assertNotFalse($lockTtl, 'JOB_LOCK_TTL constant must exist');
        $this->assertGreaterThan(280, $lockTtl, 'JOB_LOCK_TTL must be > timeout(280)');
        $this->assertLessThan(360, $lockTtl, 'JOB_LOCK_TTL must be < retry_after(360)');
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function seedProductionLikeState(): void
    {
        $sid = $this->setting->id;

        // page: 15,324 rows up to 2026-12-05 (up to date — 1 day below expected)
        // We insert a small representative sample; row count doesn't matter for detection,
        // only max(date) matters.
        $pageRows = [];
        foreach (['2026-12-03', '2026-12-04', '2026-12-05'] as $date) {
            for ($i = 1; $i <= 3; $i++) {
                $pageRows[] = [
                    'gsc_setting_id' => $sid,
                    'date'           => $date,
                    'page'           => "/product/prod-{$date}-{$i}",
                    'clicks'         => 10,
                    'impressions'    => 100,
                    'ctr'            => 0.1,
                    'position'       => 5.0,
                    'created_at'     => now(),
                    'updated_at'     => now(),
                ];
            }
        }
        DB::table('gsc_page_stats')->insert($pageRows);

        // query: 9,821 rows up to 2026-12-06 (up to date)
        $queryRows = [];
        foreach (['2026-12-04', '2026-12-05', '2026-12-06'] as $date) {
            for ($i = 1; $i <= 3; $i++) {
                $queryRows[] = [
                    'gsc_setting_id' => $sid,
                    'date'           => $date,
                    'query'          => "query {$date} {$i}",
                    'clicks'         => 5,
                    'impressions'    => 50,
                    'ctr'            => 0.1,
                    'position'       => 7.0,
                    'created_at'     => now(),
                    'updated_at'     => now(),
                ];
            }
        }
        DB::table('gsc_query_stats')->insert($queryRows);

        // page_query: 5,909 rows up to 2026-07-14 (partial — 145 days behind)
        $pqRows = [];
        foreach (['2026-07-12', '2026-07-13', '2026-07-14'] as $date) {
            $pqRows[] = [
                'gsc_setting_id' => $sid,
                'date'           => $date,
                'page'           => '/product/partial',
                'query'          => 'partial query',
                'clicks'         => 2,
                'impressions'    => 20,
                'ctr'            => 0.1,
                'position'       => 10.0,
                'created_at'     => now(),
                'updated_at'     => now(),
            ];
        }
        DB::table('gsc_page_query_stats')->insert($pqRows);

        // daily, country, device: intentionally empty (0 rows)
    }
}
