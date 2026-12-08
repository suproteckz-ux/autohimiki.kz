<?php

namespace Tests\Feature;

use App\Models\GscSetting;
use App\Models\GscSyncLog;
use App\Services\Gsc\GscApiClient;
use App\Services\Gsc\GscAuthService;
use App\Services\Gsc\GscSyncService;
use App\Services\Gsc\GscUrlResolver;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Tests for GscSyncService, GscAuthService, GscApiClient, GscUrlResolver (AH-SEO-02).
 * All Google API calls are mocked via Http::fake() — no real credentials needed.
 * Adapted for Autohimiki: entity_id = string(products.id), not sku.
 * URL patterns: /product/{slug} and /catalog/{parent}/{child}.
 */
class GscSyncServiceTest extends TestCase
{
    use RefreshDatabase;

    // 2048-bit RSA private key for test use only — never used in production
    private const TEST_PRIVATE_KEY = <<<'PEM'
-----BEGIN PRIVATE KEY-----
MIIEvAIBADANBgkqhkiG9w0BAQEFAASCBKYwggSiAgEAAoIBAQDJsDE6bTi5IEip
weCRSAk2a6ZQdbU7tGdWA2VS+EXDJfHjfyqTpivR107VE1ZagWD2qOTa2rRlMHjn
ebCxSaX84YF0HMrspWN5pz65UPB7bWkcTVvuFNIbSuW+QhryfAyUARgZUgPQPuA1
YiD7kGmd8nhGSK3PCM00MPSH9cC9dzCSC4m9yHHyT8ogok2Xtuxunm1yRzi5FZB2
OeWoa+y1XNbqH3laIPVAlCN3PJnNKwoF6TMbsS1HfGvEOKTQi4plQjR9I72nAbZ9
WrqdqLmScBP4dwC+0YzNKzk3JZ7V3PICRq0CQ/Ag2c0AF5R+VBt0QBfcvTd1/7bQ
4UCdOw0TAgMBAAECggEAHlqGe3kUSC7sJfmYObUs3G8Ewjzc0DCn5qwvKSFVT80w
+MswK2AfCH84uDJR/4qo1FEkftgwaGmMS1CnVMnf5yLsen7vfqsAwWkitFLSm84i
ZhCHF9neqciICANnOSbjNmPDGThx0NBNqlXA31YOFyfL4yQCsyhrcwHfzhXLHUMD
M0UiiuokSjfWomKfaC3SpYLiRbNXCvN04PmiRmxTqHuAVx8xRvSOew5xC7QoL8ZF
+84lFCwDVowCV3AvtG5JangU8mSf7yvYECA87Cvz97moUUAG/CSlKkOK4EXeEZEY
FnoVL9XtB9iGZL9YJQ2a2QfssXz6JPx9qEI98pHZ2QKBgQD+2LjEHPPZEex09OTy
d2+cxIX1vudI3Ic+io89xzjiMyDWpEowkpjanB8HDgg4JSoMx1MPEP8P4KBlUh/F
OcHuUbLjeOZxhK6ITyvDamZbyvNgqibLoBEKMSeaDiemcKdPsiK1eiiyaB86YSZ0
/HSf1gFKsVF8C9kfVQgiMcnVqwKBgQDKmeDssICpW3s4N2ZcFB8Kvq1eh9hVD9E/
8a7+EQ3AAmjmQP3dDHkNPyKIMdHYd77hC+bBlNKHO3zw/aTyAEui0FPP6FpkrhK+
tmNnBY4x7GNEgF4WYEtFe6sr7I2yXaBacP7LfgHGHzGoTKCqNt1g9oduXcllftIN
VLx/d3FuOQKBgFLwk4l35sChvbP+s7hZuKBrsTFedQVYiEeJbr7rZI7xluFkTKTs
QQT8xHhWT8R+C+ZmxJhlrq0rLOhsxtw4RO5b9n1jrpQJW4gPRC3wJen/7h9qoP+q
U4FeqAXST4MyrLEaR4OKg0405tzoG0z9kLMoQfleJifZ70rsMJ54V7jLAoGAVy1v
g2lPc5BRrRbpjKV71fvGTe7WP4PW3lT4n4pnCEABM1Kz6fH8BJ8uFLybNzIPiHa+
jH2lOVt3n5sE5r0Jzr0l00h/3OKqXjXM//97+C9nZ4p08dvth7B3LydSsXVoEoKc
oKNP0BiMHYcbeyKwj5CFJhBlIK85Y1Ma6R5USMECgYALmqwo1/1s/YC32XPyRfC1
g3+e1YxW+6ofWLfkj1g4avSlmY9fplgLjUkEkOrASYphWOoxZb4kJi9Nva+skU8g
N9hR/LwN1UDxoQfqRCbIJdXCQA7+p7ZnHOPzQNnpn9jYe/8xJFFzFraXJ0vK+Jfx
nxeudzSjItXhKWeRv6za+A==
-----END PRIVATE KEY-----
PEM;

    private function makeSetting(array $overrides = []): GscSetting
    {
        $keyJson = json_encode([
            'type'         => 'service_account',
            'project_id'   => 'test-project',
            'private_key'  => self::TEST_PRIVATE_KEY,
            'client_email' => 'test@test-project.iam.gserviceaccount.com',
        ]);

        return GscSetting::create(array_merge([
            'site_url'              => 'https://autohimiki.kz/',
            'service_account_email' => 'test@test-project.iam.gserviceaccount.com',
            'encrypted_key_json'    => Crypt::encrypt($keyJson),
            'is_active'             => true,
        ], $overrides));
    }

    private function stubAuth(): void
    {
        $this->app->bind(GscAuthService::class, function () {
            return new class extends GscAuthService {
                public function getAccessToken(GscSetting $setting): string
                {
                    return 'fake-access-token';
                }
            };
        });
    }

    private function fakeSearchConsoleResponse(array $rows): void
    {
        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*'        => Http::response(['rows' => $rows], 200),
            'https://searchconsole.googleapis.com/v1/urlInspection/*' => Http::response(['inspectionResult' => []], 200),
        ]);
    }

    // ─── GscSetting model ───────────────────────────────────────────────────

    public function test_gsc_setting_encrypts_and_decrypts_key(): void
    {
        $setting = $this->makeSetting();
        $this->assertTrue($setting->hasKey());

        $decoded = $setting->decryptKeyJson();
        $this->assertSame('test@test-project.iam.gserviceaccount.com', $decoded['client_email']);
    }

    public function test_gsc_setting_active_returns_null_when_none(): void
    {
        $this->assertNull(GscSetting::active());
    }

    public function test_gsc_setting_active_returns_active_setting(): void
    {
        $setting = $this->makeSetting(['is_active' => true]);
        $this->assertNotNull(GscSetting::active());
        $this->assertSame($setting->id, GscSetting::active()->id);
    }

    public function test_gsc_setting_has_key_false_when_no_key(): void
    {
        $setting = GscSetting::create(['site_url' => 'https://autohimiki.kz/', 'is_active' => false]);
        $this->assertFalse($setting->hasKey());
    }

    public function test_decrypt_throws_when_no_key(): void
    {
        $setting = GscSetting::create(['site_url' => 'https://autohimiki.kz/', 'is_active' => false]);
        $this->expectException(\RuntimeException::class);
        $setting->decryptKeyJson();
    }

    // ─── GscAuthService ─────────────────────────────────────────────────────

    public function test_auth_service_builds_jwt_and_exchanges_for_token(): void
    {
        $setting = $this->makeSetting();

        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'real-fake-token',
                'expires_in'   => 3600,
            ], 200),
        ]);

        Cache::forget('gsc_access_token_' . $setting->id);

        $token = app(GscAuthService::class)->getAccessToken($setting);
        $this->assertSame('real-fake-token', $token);

        Http::assertSent(fn ($req) =>
            str_contains($req->url(), 'oauth2.googleapis.com/token')
        );
    }

    public function test_auth_service_throws_on_failed_token_response(): void
    {
        $setting = $this->makeSetting();

        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant'], 400),
        ]);

        Cache::forget('gsc_access_token_' . $setting->id);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/token request failed/i');
        app(GscAuthService::class)->getAccessToken($setting);
    }

    // ─── GscApiClient ───────────────────────────────────────────────────────

    public function test_api_client_queries_search_analytics(): void
    {
        $setting = $this->makeSetting();
        $this->stubAuth();
        $this->fakeSearchConsoleResponse([
            ['keys' => ['2026-01-01'], 'clicks' => 10, 'impressions' => 100, 'ctr' => 0.1, 'position' => 5.0],
        ]);

        $client = app(GscApiClient::class);
        $result = $client->querySearchAnalytics($setting, [
            'startDate'  => '2026-01-01',
            'endDate'    => '2026-01-31',
            'dimensions' => ['date'],
        ]);

        $this->assertArrayHasKey('rows', $result);
        $this->assertCount(1, $result['rows']);
    }

    public function test_api_client_throws_on_api_error(): void
    {
        $setting = $this->makeSetting();
        $this->stubAuth();

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*' => Http::response(
                ['error' => ['message' => 'Permission denied']], 403
            ),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/Permission denied/');
        app(GscApiClient::class)->querySearchAnalytics($setting, [
            'startDate' => '2026-01-01', 'endDate' => '2026-01-31', 'dimensions' => ['date'],
        ]);
    }

    // ─── GscSyncService ─────────────────────────────────────────────────────

    public function test_incremental_sync_creates_sync_log(): void
    {
        $setting = $this->makeSetting();
        $this->stubAuth();
        $this->fakeSearchConsoleResponse([]);

        $log = app(GscSyncService::class)->runIncrementalSync($setting);

        $this->assertSame('incremental', $log->type);
        $this->assertSame('completed', $log->status);
        $this->assertNotNull($log->completed_at);
    }

    public function test_sync_imports_daily_stats(): void
    {
        $setting = $this->makeSetting();
        $this->stubAuth();

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*' => function ($request) {
                $body = json_decode($request->body(), true);
                $dims = $body['dimensions'] ?? [];
                if ($dims === ['date']) {
                    return Http::response(['rows' => [
                        ['keys' => ['2026-11-01'], 'clicks' => 50, 'impressions' => 500, 'ctr' => 0.1, 'position' => 3.5],
                    ]], 200);
                }
                return Http::response(['rows' => []], 200);
            },
        ]);

        app(GscSyncService::class)->runIncrementalSync($setting);

        $row = DB::table('gsc_daily_stats')
            ->where('gsc_setting_id', $setting->id)
            ->where('date', '2026-11-01')
            ->first();

        $this->assertNotNull($row);
        $this->assertSame(50, (int) $row->clicks);
        $this->assertSame(500, (int) $row->impressions);
    }

    public function test_sync_marks_failed_on_api_error(): void
    {
        $setting = $this->makeSetting();
        $this->stubAuth();

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*' => Http::response(['error' => ['message' => 'Error']], 500),
        ]);

        $log = app(GscSyncService::class)->runIncrementalSync($setting);

        $this->assertSame('failed', $log->status);
        $this->assertNotEmpty($log->error_message);
    }

    public function test_sync_upserts_dont_duplicate_rows(): void
    {
        $setting   = $this->makeSetting();
        $this->stubAuth();
        $callCount = 0;

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*' => function ($request) use (&$callCount) {
                $callCount++;
                $body  = json_decode($request->body(), true);
                $dims  = $body['dimensions'] ?? [];
                if ($dims === ['date']) {
                    $clicks = $callCount <= 5 ? 50 : 60;
                    return Http::response(['rows' => [
                        ['keys' => ['2026-11-01'], 'clicks' => $clicks, 'impressions' => 500, 'ctr' => 0.1, 'position' => 3.5],
                    ]], 200);
                }
                return Http::response(['rows' => []], 200);
            },
        ]);

        $syncService = app(GscSyncService::class);
        $syncService->runIncrementalSync($setting);
        $syncService->runIncrementalSync($setting);

        $count = DB::table('gsc_daily_stats')
            ->where('gsc_setting_id', $setting->id)
            ->where('date', '2026-11-01')
            ->count();
        $this->assertSame(1, $count, 'Upsert must not duplicate rows');

        $row = DB::table('gsc_daily_stats')
            ->where('gsc_setting_id', $setting->id)
            ->where('date', '2026-11-01')
            ->first();
        $this->assertSame(60, (int) $row->clicks, 'Row should be updated with latest data');
    }

    public function test_sync_updates_last_sync_at(): void
    {
        $setting = $this->makeSetting();
        $this->stubAuth();
        $this->fakeSearchConsoleResponse([]);

        app(GscSyncService::class)->runIncrementalSync($setting);

        $setting->refresh();
        $this->assertNotNull($setting->last_sync_at);
    }

    // ─── GscUrlResolver ─────────────────────────────────────────────────────

    public function test_url_resolver_maps_home(): void
    {
        $result = app(GscUrlResolver::class)->resolve('https://autohimiki.kz/');
        $this->assertSame('page', $result['entity_type']);
        $this->assertSame('home', $result['entity_id']);
    }

    public function test_url_resolver_maps_product_url_via_slug(): void
    {
        $catId = $this->seedCategory('URL Resolver Test Cat', 'url-resolver-cat');
        $productId = DB::table('products')->insertGetId([
            'category_id' => $catId,
            'name'        => 'Test Product',
            'slug'        => 'test-product-slug-001',
            'sku'         => 'TP-001',
            'price'       => 1000.00,
            'in_stock'    => 1,
            'quantity'    => 1,
            'is_active'   => 1,
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);

        $result = app(GscUrlResolver::class)->resolve('https://autohimiki.kz/product/test-product-slug-001');
        $this->assertSame('product', $result['entity_type']);
        $this->assertSame((string) $productId, $result['entity_id'],
            'entity_id must be the integer products.id cast to string, not the sku');
    }

    public function test_url_resolver_maps_root_category_url(): void
    {
        $catId = DB::table('categories')->insertGetId([
            'name'       => 'Автохимия',
            'slug'       => 'avtohimiya-root',
            'is_active'  => 1,
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $result = app(GscUrlResolver::class)->resolve('https://autohimiki.kz/catalog/avtohimiya-root');
        $this->assertSame('category', $result['entity_type']);
        $this->assertSame((string) $catId, $result['entity_id']);
    }

    public function test_url_resolver_maps_subcategory_url_via_parent_child_slugs(): void
    {
        $parentId = DB::table('categories')->insertGetId([
            'name'       => 'Автохимия',
            'slug'       => 'avtohimiya-parent',
            'is_active'  => 1,
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $childId = DB::table('categories')->insertGetId([
            'parent_id'  => $parentId,
            'name'       => 'Незамерзайка',
            'slug'       => 'nezamerzajka-child',
            'is_active'  => 1,
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $result = app(GscUrlResolver::class)->resolve('https://autohimiki.kz/catalog/avtohimiya-parent/nezamerzajka-child');
        $this->assertSame('category', $result['entity_type']);
        $this->assertSame((string) $childId, $result['entity_id']);
    }

    public function test_url_resolver_returns_null_for_unknown(): void
    {
        $result = app(GscUrlResolver::class)->resolve('https://autohimiki.kz/some/unknown/path/xyz');
        $this->assertNull($result['entity_type']);
        $this->assertNull($result['entity_id']);
    }

    public function test_url_resolver_does_not_resolve_nonexistent_slug(): void
    {
        $result = app(GscUrlResolver::class)->resolve('https://autohimiki.kz/product/non-existent-slug');
        $this->assertNull($result['entity_type'], 'Unknown product slug must return null');
    }

    public function test_sync_does_not_abort_on_bad_page_url(): void
    {
        $setting = $this->makeSetting();
        $this->stubAuth();

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*' => function ($request) {
                $body = json_decode($request->body(), true);
                $dims = $body['dimensions'] ?? [];
                if ($dims === ['date', 'page']) {
                    return Http::response(['rows' => [
                        ['keys' => ['2026-11-01', 'https://autohimiki.kz/catalog/any-unknown-slug'], 'clicks' => 1, 'impressions' => 10, 'ctr' => 0.1, 'position' => 5.0],
                    ]], 200);
                }
                return Http::response(['rows' => []], 200);
            },
        ]);

        $log = app(GscSyncService::class)->runIncrementalSync($setting);

        $this->assertSame('completed', $log->status, 'Sync must complete even when page URL cannot be resolved');
    }

    // ─── Pagination ─────────────────────────────────────────────────────────

    public function test_sync_sends_startRow_in_all_api_requests(): void
    {
        $setting = $this->makeSetting();
        $this->stubAuth();

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*' => Http::response(['rows' => []], 200),
        ]);

        app(GscSyncService::class)->runIncrementalSync($setting);

        Http::assertSent(function ($request) {
            $body = json_decode($request->body(), true);
            return array_key_exists('startRow', $body);
        });
    }

    public function test_sync_requests_second_page_when_first_is_full(): void
    {
        $setting        = $this->makeSetting();
        $this->stubAuth();
        $startRowsSeen  = [];
        $queryCallIndex = 0;
        $pageSize       = 1000;

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*' => function ($request) use (&$startRowsSeen, &$queryCallIndex, $pageSize) {
                $body = json_decode($request->body(), true);
                $dims = $body['dimensions'] ?? [];

                if ($dims === ['date', 'query']) {
                    $startRow        = (int) ($body['startRow'] ?? 0);
                    $startRowsSeen[] = $startRow;
                    $queryCallIndex++;

                    if ($queryCallIndex === 1) {
                        $rows = [];
                        for ($i = 0; $i < $pageSize; $i++) {
                            $rows[] = [
                                'keys'        => ['2026-01-01', "q{$i}"],
                                'clicks'      => 1,
                                'impressions' => 2,
                                'ctr'         => 0.5,
                                'position'    => 5.0,
                            ];
                        }
                        return Http::response(['rows' => $rows], 200);
                    }

                    return Http::response(['rows' => []], 200);
                }

                return Http::response(['rows' => []], 200);
            },
        ]);

        $log = app(GscSyncService::class)->runIncrementalSync($setting);

        $this->assertSame('completed', $log->status);
        $this->assertContains($pageSize, $startRowsSeen,
            "Must request second page at startRow={$pageSize} after full first page");
    }

    // ─── Page+query memory-safe import ──────────────────────────────────────

    public function test_page_query_sync_sends_single_day_api_requests(): void
    {
        $setting = $this->makeSetting();
        $this->stubAuth();
        Carbon::setTestNow('2026-12-06');

        $pqDates = [];

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*' => function ($req) use (&$pqDates) {
                $body = json_decode($req->body(), true);
                if (($body['dimensions'] ?? []) === ['date', 'page', 'query']) {
                    $pqDates[] = [$body['startDate'] ?? '', $body['endDate'] ?? ''];
                }
                return Http::response(['rows' => []], 200);
            },
        ]);

        $log = app(GscSyncService::class)->runPageQuerySync($setting, months: 1, resume: false);

        Carbon::setTestNow();

        $this->assertSame('completed', $log->status);
        $this->assertNotEmpty($pqDates, 'Must have made at least one page+query API call');

        foreach ($pqDates as [$start, $end]) {
            $this->assertSame($start, $end, "Each page+query API call must span one day (start={$start}, end={$end})");
        }
    }

    public function test_page_query_sync_saves_checkpoint_after_each_day(): void
    {
        $setting = $this->makeSetting();
        $this->stubAuth();
        Carbon::setTestNow('2026-11-10');

        $processedDays = [];

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*' => function ($req) use (&$processedDays) {
                $body = json_decode($req->body(), true);
                if (($body['dimensions'] ?? []) === ['date', 'page', 'query']) {
                    $processedDays[] = $body['startDate'];
                }
                return Http::response(['rows' => []], 200);
            },
        ]);

        $ckptKey = "gsc_pq_ckpt_{$setting->id}";
        Cache::forget($ckptKey);

        $log = app(GscSyncService::class)->runPageQuerySync($setting, months: 1, resume: false);
        Carbon::setTestNow();

        $this->assertSame('completed', $log->status);
        $this->assertNull(Cache::get($ckptKey), 'Checkpoint must be cleared after successful completion');
        $this->assertNotEmpty($processedDays, 'At least one day must have been processed');
    }

    public function test_page_query_sync_resumes_from_checkpoint(): void
    {
        $setting = $this->makeSetting();
        $this->stubAuth();
        Carbon::setTestNow('2026-11-10');

        $ckptKey = "gsc_pq_ckpt_{$setting->id}";
        Cache::put($ckptKey, '2026-11-05', 3600);

        $pqDates = [];

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*' => function ($req) use (&$pqDates) {
                $body = json_decode($req->body(), true);
                if (($body['dimensions'] ?? []) === ['date', 'page', 'query']) {
                    $pqDates[] = $body['startDate'];
                }
                return Http::response(['rows' => []], 200);
            },
        ]);

        $log = app(GscSyncService::class)->runPageQuerySync($setting, months: 1, resume: true);
        Carbon::setTestNow();

        $this->assertSame('completed', $log->status);
        $this->assertContains('2026-11-06', $pqDates);
        $this->assertContains('2026-11-07', $pqDates);
        $this->assertContains('2026-11-08', $pqDates);
        $this->assertNotContains('2026-11-05', $pqDates, 'Day at checkpoint must be skipped');
        $this->assertNotContains('2026-10-11', $pqDates, 'Days before checkpoint must be skipped');
    }

    public function test_page_query_sync_reset_clears_checkpoint(): void
    {
        $setting = $this->makeSetting();
        $this->stubAuth();
        Carbon::setTestNow('2026-11-10');

        $ckptKey = "gsc_pq_ckpt_{$setting->id}";
        Cache::put($ckptKey, '2026-11-08', 3600);

        $pqDates = [];

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*' => function ($req) use (&$pqDates) {
                $body = json_decode($req->body(), true);
                if (($body['dimensions'] ?? []) === ['date', 'page', 'query']) {
                    $pqDates[] = $body['startDate'];
                }
                return Http::response(['rows' => []], 200);
            },
        ]);

        $log = app(GscSyncService::class)->runPageQuerySync($setting, months: 1, resume: false);
        Carbon::setTestNow();

        $this->assertSame('completed', $log->status);
        $this->assertNotEmpty($pqDates, 'All days must be processed when reset');
        $this->assertContains('2026-10-11', $pqDates, 'First day of range must be processed after reset');
    }

    public function test_page_query_sync_preserves_checkpoint_on_failure(): void
    {
        $setting     = $this->makeSetting();
        $this->stubAuth();
        Carbon::setTestNow('2026-11-06');

        $ckptKey      = "gsc_pq_ckpt_{$setting->id}";
        $priorGoodDay = '2026-10-15';
        Cache::put($ckptKey, $priorGoodDay, 3600);

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*' => function ($req) {
                $body = json_decode($req->body(), true);
                if (($body['dimensions'] ?? []) === ['date', 'page', 'query']) {
                    return Http::response(['error' => ['message' => 'Simulated API failure']], 503);
                }
                return Http::response(['rows' => []], 200);
            },
        ]);

        $log        = app(GscSyncService::class)->runPageQuerySync($setting, months: 1, resume: true);
        $checkpoint = Cache::get($ckptKey);
        Carbon::setTestNow();

        $this->assertSame('failed', $log->status, 'Log must be failed when API throws');
        $this->assertNotNull($checkpoint, 'Checkpoint must not be cleared after failure');
        $this->assertSame($priorGoodDay, $checkpoint, 'Checkpoint must remain at last good day before failure');
    }

    // ─── Day-by-day for pages and queries ───────────────────────────────────

    public function test_sync_pages_sends_single_day_requests(): void
    {
        $setting = $this->makeSetting();
        $this->stubAuth();
        Carbon::setTestNow('2026-12-07');

        $pageDates = [];

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*' => function ($req) use (&$pageDates) {
                $body = json_decode($req->body(), true);
                if (($body['dimensions'] ?? []) === ['date', 'page']) {
                    $pageDates[] = [$body['startDate'] ?? '', $body['endDate'] ?? ''];
                }
                return Http::response(['rows' => []], 200);
            },
        ]);

        $log = app(GscSyncService::class)->runIncrementalSync($setting);
        Carbon::setTestNow();

        $this->assertSame('completed', $log->status);
        $this->assertNotEmpty($pageDates, 'Must have made at least one page-stats API call');

        foreach ($pageDates as [$start, $end]) {
            $this->assertSame($start, $end, "Each page-stats API call must span one day (start={$start}, end={$end})");
        }
    }

    public function test_sync_queries_sends_single_day_requests(): void
    {
        $setting = $this->makeSetting();
        $this->stubAuth();
        Carbon::setTestNow('2026-12-07');

        $queryDates = [];

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*' => function ($req) use (&$queryDates) {
                $body = json_decode($req->body(), true);
                if (($body['dimensions'] ?? []) === ['date', 'query']) {
                    $queryDates[] = [$body['startDate'] ?? '', $body['endDate'] ?? ''];
                }
                return Http::response(['rows' => []], 200);
            },
        ]);

        $log = app(GscSyncService::class)->runIncrementalSync($setting);
        Carbon::setTestNow();

        $this->assertSame('completed', $log->status);
        $this->assertNotEmpty($queryDates, 'Must have made at least one query-stats API call');

        foreach ($queryDates as [$start, $end]) {
            $this->assertSame($start, $end, "Each query-stats API call must span one day (start={$start}, end={$end})");
        }
    }

    public function test_stale_running_sync_log_is_marked_interrupted(): void
    {
        $setting = $this->makeSetting();
        $this->stubAuth();
        $this->fakeSearchConsoleResponse([]);

        $staleId = DB::table('gsc_sync_logs')->insertGetId([
            'gsc_setting_id' => $setting->id,
            'type'           => 'incremental',
            'status'         => 'running',
            'date_from'      => '2026-12-01',
            'date_to'        => '2026-12-05',
            'started_at'     => now()->subHours(3),
            'created_at'     => now()->subHours(3),
            'updated_at'     => now()->subHours(3),
        ]);

        app(GscSyncService::class)->runIncrementalSync($setting);

        $stale = DB::table('gsc_sync_logs')->find($staleId);
        $this->assertSame('interrupted', $stale->status,
            'Stale running log must be marked interrupted at start of next sync');
        $this->assertNotNull($stale->completed_at);
        $this->assertNotEmpty($stale->error_message);
    }

    // ─── remapEntities ───────────────────────────────────────────────────────

    public function test_remap_entities_resolves_null_rows(): void
    {
        $setting = $this->makeSetting();

        $catId = $this->seedCategory('Remap Test', 'remap-cat');
        $productId = DB::table('products')->insertGetId([
            'category_id' => $catId,
            'name'        => 'Remap Product',
            'slug'        => 'remap-product-slug',
            'sku'         => 'REMAP-001',
            'price'       => 100.00,
            'in_stock'    => 1,
            'quantity'    => 1,
            'is_active'   => 1,
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);

        DB::table('gsc_page_stats')->insert([
            [
                'gsc_setting_id' => $setting->id,
                'date'           => '2026-11-01',
                'page'           => 'https://autohimiki.kz/product/remap-product-slug',
                'clicks'         => 5,
                'impressions'    => 50,
                'ctr'            => 0.1,
                'position'       => 4.0,
                'entity_type'    => null,
                'entity_id'      => null,
                'created_at'     => now(),
                'updated_at'     => now(),
            ],
            [
                'gsc_setting_id' => $setting->id,
                'date'           => '2026-11-01',
                'page'           => 'https://autohimiki.kz/some/unknown/path',
                'clicks'         => 1,
                'impressions'    => 10,
                'ctr'            => 0.1,
                'position'       => 8.0,
                'entity_type'    => null,
                'entity_id'      => null,
                'created_at'     => now(),
                'updated_at'     => now(),
            ],
        ]);

        $updated = app(GscSyncService::class)->remapEntities($setting);

        $this->assertSame(1, $updated, 'Only resolvable rows should be updated');

        $resolved = DB::table('gsc_page_stats')
            ->where('gsc_setting_id', $setting->id)
            ->where('page', 'https://autohimiki.kz/product/remap-product-slug')
            ->first();

        $this->assertSame('product', $resolved->entity_type);
        $this->assertSame((string) $productId, $resolved->entity_id,
            'entity_id must be the integer products.id cast to string');
    }

    // ─── Scheduler registration ──────────────────────────────────────────────

    public function test_incremental_sync_is_scheduled(): void
    {
        $events = app(\Illuminate\Console\Scheduling\Schedule::class)->events();
        $found  = false;
        foreach ($events as $event) {
            if (str_contains($event->command ?? '', 'gsc:incremental-sync')) {
                $found = true;
                break;
            }
        }
        $this->assertTrue($found, 'gsc:incremental-sync must be registered in the scheduler');
    }

    // ─── Widget event listeners ──────────────────────────────────────────────

    public function test_gsc_stats_widget_declares_period_listener(): void
    {
        $method = new \ReflectionMethod(\App\Filament\Widgets\GscStatsWidget::class, 'updatePeriod');
        $attrs  = $method->getAttributes(\Livewire\Attributes\On::class);

        $this->assertNotEmpty($attrs, 'GscStatsWidget::updatePeriod must declare #[On] attribute');
        $this->assertSame(['gscPeriodChanged'], $attrs[0]->getArguments(), 'Must listen for gscPeriodChanged event');
    }

    public function test_gsc_clicks_chart_widget_declares_period_listener(): void
    {
        $method = new \ReflectionMethod(\App\Filament\Widgets\GscClicksChartWidget::class, 'updatePeriod');
        $attrs  = $method->getAttributes(\Livewire\Attributes\On::class);

        $this->assertNotEmpty($attrs, 'GscClicksChartWidget::updatePeriod must declare #[On] attribute');
        $this->assertSame(['gscPeriodChanged'], $attrs[0]->getArguments(), 'Must listen for gscPeriodChanged event');
    }

    // ─── Helpers ─────────────────────────────────────────────────────────────

    private function seedCategory(string $name, string $slug, ?int $parentId = null): int
    {
        return DB::table('categories')->insertGetId([
            'parent_id'  => $parentId,
            'name'       => $name,
            'slug'       => $slug,
            'is_active'  => 1,
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
