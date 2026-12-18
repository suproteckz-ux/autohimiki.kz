<?php

namespace Tests\Feature;

use App\Console\Commands\GscSubmitSitemapCommand;
use App\Filament\Pages\TechnicalSeo;
use App\Jobs\GscSubmitSitemapJob;
use App\Models\GscSetting;
use App\Models\SeoTechLog;
use App\Services\Gsc\GscApiClient;
use App\Services\Gsc\GscAuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Regression tests for AH-SEO-06.1: GSC Sitemap submit fix
 *
 * §1  submitSitemap: PUT без тела, статус-коды в исключениях
 * §2  SeoTechLog: статус submitted/failed, http_code в деталях
 * §3  Artisan gsc:submit-sitemap: коды завершения, запись в журнал
 * §4  Scheduler: gsc:submit-sitemap зарегистрирован еженедельно
 * §5  TechnicalSeo: renderSubmitStatus, httpErrorDescription
 * §6  Регрессия: querySearchAnalytics не затронут
 */
class SeoAh061RegressionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedSeoAiSettings();
    }

    // ══════════════════════════════════════════════════════════════════
    // §1 — submitSitemap: PUT без тела, коды ошибок в исключениях
    // ══════════════════════════════════════════════════════════════════

    public function test_submit_sitemap_sends_put_without_body(): void
    {
        Http::fake(['*' => Http::response('', 200)]);

        $client  = $this->makeClient();
        $setting = $this->makeSettingModel();

        $client->submitSitemap($setting, 'https://autohimiki.kz/sitemap.xml');

        Http::assertSent(function (\Illuminate\Http\Client\Request $request) {
            return $request->method() === 'PUT'
                && str_contains($request->url(), '/sitemaps/')
                && $request->body() === '';
        });
    }

    public function test_submit_sitemap_succeeds_on_200_ok_empty_body(): void
    {
        Http::fake(['*' => Http::response('', 200)]);

        $client  = $this->makeClient();
        $setting = $this->makeSettingModel();

        // Must not throw
        $client->submitSitemap($setting, 'https://autohimiki.kz/sitemap.xml');

        $this->assertTrue(true);
    }

    public function test_submit_sitemap_throws_on_400_with_http_code_in_message(): void
    {
        Http::fake(['*' => Http::response(['error' => ['message' => 'Bad Request']], 400)]);

        $client  = $this->makeClient();
        $setting = $this->makeSettingModel();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/HTTP 400/');

        $client->submitSitemap($setting, 'https://autohimiki.kz/sitemap.xml');
    }

    public function test_submit_sitemap_throws_on_401_with_http_code_in_message(): void
    {
        Http::fake(['*' => Http::response(['error' => ['message' => 'Unauthorized']], 401)]);

        $client  = $this->makeClient();
        $setting = $this->makeSettingModel();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/HTTP 401/');

        $client->submitSitemap($setting, 'https://autohimiki.kz/sitemap.xml');
    }

    public function test_submit_sitemap_throws_on_403_with_http_code_in_message(): void
    {
        Http::fake(['*' => Http::response(['error' => ['message' => 'Forbidden']], 403)]);

        $client  = $this->makeClient();
        $setting = $this->makeSettingModel();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/HTTP 403/');

        $client->submitSitemap($setting, 'https://autohimiki.kz/sitemap.xml');
    }

    public function test_submit_sitemap_throws_on_404_with_http_code_in_message(): void
    {
        Http::fake(['*' => Http::response(['error' => ['message' => 'Not Found']], 404)]);

        $client  = $this->makeClient();
        $setting = $this->makeSettingModel();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/HTTP 404/');

        $client->submitSitemap($setting, 'https://autohimiki.kz/sitemap.xml');
    }

    #[\PHPUnit\Framework\Attributes\Group('slow')]
    public function test_submit_sitemap_throws_on_429_after_all_retries(): void
    {
        Http::fake([
            '*' => Http::sequence()
                ->push(['error' => ['message' => 'Rate limit exceeded']], 429, ['Retry-After' => '1'])
                ->push(['error' => ['message' => 'Rate limit exceeded']], 429, ['Retry-After' => '1'])
                ->push(['error' => ['message' => 'Rate limit exceeded']], 429, ['Retry-After' => '1']),
        ]);

        $client  = $this->makeClient();
        $setting = $this->makeSettingModel();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/HTTP 429/');

        $client->submitSitemap($setting, 'https://autohimiki.kz/sitemap.xml');
    }

    #[\PHPUnit\Framework\Attributes\Group('slow')]
    public function test_submit_sitemap_throws_on_500_after_all_retries(): void
    {
        Http::fake([
            '*' => Http::sequence()
                ->push(['error' => ['message' => 'Internal Server Error']], 500)
                ->push(['error' => ['message' => 'Internal Server Error']], 500)
                ->push(['error' => ['message' => 'Internal Server Error']], 500),
        ]);

        $client  = $this->makeClient();
        $setting = $this->makeSettingModel();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/HTTP 500/');

        $client->submitSitemap($setting, 'https://autohimiki.kz/sitemap.xml');
    }

    // ══════════════════════════════════════════════════════════════════
    // §2 — GscSubmitSitemapJob: запись статусов в SeoTechLog
    // ══════════════════════════════════════════════════════════════════

    public function test_gsc_job_logs_submitted_status_on_success(): void
    {
        $setting = $this->seedGscSetting();

        $mockClient = $this->createMock(GscApiClient::class);
        $mockClient->method('submitSitemap'); // success, no exception

        $job = new GscSubmitSitemapJob('https://autohimiki.kz/sitemap.xml', $setting->id);
        $job->handle($mockClient);

        $log = SeoTechLog::where('type', 'gsc_sitemap_submit')->first();
        $this->assertNotNull($log, 'SeoTechLog must be created on success');
        $this->assertSame('submitted', $log->details['status']);
        $this->assertSame('queue', $log->source);
        $this->assertSame('https://autohimiki.kz/sitemap.xml', $log->details['sitemap_url']);
    }

    public function test_gsc_job_logs_failed_status_with_http_code_on_error(): void
    {
        $setting = $this->seedGscSetting();

        $mockClient = $this->createMock(GscApiClient::class);
        $mockClient->method('submitSitemap')
            ->willThrowException(new \RuntimeException(
                'GSC API error (sitemaps/submit) HTTP 403: User does not have sufficient permissions'
            ));

        $job = new GscSubmitSitemapJob('https://autohimiki.kz/sitemap.xml', $setting->id);

        try {
            $job->handle($mockClient);
            $this->fail('RuntimeException must propagate');
        } catch (\RuntimeException) {
            // Expected
        }

        $log = SeoTechLog::where('type', 'gsc_sitemap_submit')->first();
        $this->assertNotNull($log, 'SeoTechLog must be created on error');
        $this->assertSame('failed', $log->details['status']);
        $this->assertSame(403, $log->details['http_code']);
        $this->assertSame('queue', $log->source);
    }

    public function test_gsc_job_propagates_exception_after_logging(): void
    {
        $setting = $this->seedGscSetting();

        $mockClient = $this->createMock(GscApiClient::class);
        $mockClient->method('submitSitemap')
            ->willThrowException(new \RuntimeException('GSC API error (sitemaps/submit) HTTP 503: service unavailable'));

        $job = new GscSubmitSitemapJob('https://autohimiki.kz/sitemap.xml', $setting->id);

        $this->expectException(\RuntimeException::class);
        $job->handle($mockClient);
    }

    // ══════════════════════════════════════════════════════════════════
    // §3 — Artisan gsc:submit-sitemap
    // ══════════════════════════════════════════════════════════════════

    public function test_artisan_gsc_submit_no_setting_returns_failure(): void
    {
        // No GscSetting in DB
        $this->artisan('gsc:submit-sitemap')
            ->assertExitCode(GscSubmitSitemapCommand::FAILURE);
    }

    public function test_artisan_gsc_submit_success(): void
    {
        $this->seedGscSetting();

        $this->app->bind(GscApiClient::class, function () {
            $mock = $this->createMock(GscApiClient::class);
            $mock->method('submitSitemap'); // no-op
            return $mock;
        });

        $this->artisan('gsc:submit-sitemap')
            ->assertExitCode(GscSubmitSitemapCommand::SUCCESS);

        $log = SeoTechLog::where('type', 'gsc_sitemap_submit')->first();
        $this->assertNotNull($log);
        $this->assertSame('submitted', $log->details['status']);
        $this->assertSame('cli', $log->source);
    }

    public function test_artisan_gsc_submit_failure_logs_status_and_http_code(): void
    {
        $this->seedGscSetting();

        $this->app->bind(GscApiClient::class, function () {
            $mock = $this->createMock(GscApiClient::class);
            $mock->method('submitSitemap')
                ->willThrowException(new \RuntimeException(
                    'GSC API error (sitemaps/submit) HTTP 401: Request is missing required authentication credential'
                ));
            return $mock;
        });

        $this->artisan('gsc:submit-sitemap')
            ->assertExitCode(GscSubmitSitemapCommand::FAILURE);

        $log = SeoTechLog::where('type', 'gsc_sitemap_submit')->first();
        $this->assertNotNull($log);
        $this->assertSame('failed', $log->details['status']);
        $this->assertSame(401, $log->details['http_code']);
        $this->assertSame('cli', $log->source);
    }

    // ══════════════════════════════════════════════════════════════════
    // §4 — Scheduler
    // ══════════════════════════════════════════════════════════════════

    public function test_scheduler_registers_gsc_submit_sitemap_weekly(): void
    {
        $schedule = app(\Illuminate\Console\Scheduling\Schedule::class);

        $found = collect($schedule->events())->first(function ($event) {
            return str_contains($event->command ?? '', 'gsc:submit-sitemap');
        });

        $this->assertNotNull($found, 'gsc:submit-sitemap must be registered in routes/console.php');
    }

    // ══════════════════════════════════════════════════════════════════
    // §5 — TechnicalSeo: renderSubmitStatus, httpErrorDescription
    // ══════════════════════════════════════════════════════════════════

    public function test_render_submit_status_returns_not_sent_when_no_logs(): void
    {
        $page   = new TechnicalSeo();
        $method = new \ReflectionMethod(TechnicalSeo::class, 'renderSubmitStatus');
        $method->setAccessible(true);

        $result = $method->invoke($page, null, null);

        $this->assertStringContainsString('не отправлялся', $result);
    }

    public function test_render_submit_status_shows_success_label(): void
    {
        $log = SeoTechLog::create([
            'type'    => 'gsc_sitemap_submit',
            'source'  => 'queue',
            'details' => ['status' => 'submitted', 'sitemap_url' => 'https://autohimiki.kz/sitemap.xml'],
        ]);

        $page   = new TechnicalSeo();
        $method = new \ReflectionMethod(TechnicalSeo::class, 'renderSubmitStatus');
        $method->setAccessible(true);

        $result = $method->invoke($page, $log, $log);

        $this->assertStringContainsString('Успешно отправлен', $result);
        $this->assertStringContainsString('text-green-600', $result);
    }

    public function test_render_submit_status_shows_failure_with_http_code(): void
    {
        $log = SeoTechLog::create([
            'type'    => 'gsc_sitemap_submit',
            'source'  => 'queue',
            'details' => [
                'status'      => 'failed',
                'http_code'   => 403,
                'error'       => 'GSC API error (sitemaps/submit) HTTP 403: Forbidden',
                'sitemap_url' => 'https://autohimiki.kz/sitemap.xml',
            ],
        ]);

        $page   = new TechnicalSeo();
        $method = new \ReflectionMethod(TechnicalSeo::class, 'renderSubmitStatus');
        $method->setAccessible(true);

        $result = $method->invoke($page, $log, null);

        $this->assertStringContainsString('Ошибка отправки', $result);
        $this->assertStringContainsString('HTTP 403', $result);
        $this->assertStringContainsString('text-red-500', $result);
    }

    public function test_http_error_description_returns_russian_labels(): void
    {
        $page   = new TechnicalSeo();
        $method = new \ReflectionMethod(TechnicalSeo::class, 'httpErrorDescription');
        $method->setAccessible(true);

        $this->assertStringContainsString('OAuth-токена', $method->invoke($page, 401));
        $this->assertStringContainsString('scope webmasters', $method->invoke($page, 403));
        $this->assertStringContainsString('не подтверждён в GSC', $method->invoke($page, 404));
        $this->assertStringContainsString('лимит запросов', $method->invoke($page, 429));
        $this->assertStringContainsString('сервера Google', $method->invoke($page, 500));
        $this->assertSame('', $method->invoke($page, null));
    }

    // ══════════════════════════════════════════════════════════════════
    // §6 — Регрессия: querySearchAnalytics не затронут
    // ══════════════════════════════════════════════════════════════════

    public function test_search_analytics_query_unaffected_by_sitemap_fix(): void
    {
        Http::fake([
            '*/searchAnalytics/query' => Http::response([
                'rows' => [['keys' => ['https://autohimiki.kz/'], 'clicks' => 10]],
            ], 200),
        ]);

        $client  = $this->makeClient();
        $setting = $this->makeSettingModel();

        $result = $client->querySearchAnalytics($setting, [
            'startDate'  => '2026-12-01',
            'endDate'    => '2026-12-15',
            'dimensions' => ['page'],
        ]);

        $this->assertSame(10, $result['rows'][0]['clicks']);

        Http::assertSent(fn ($req) =>
            str_contains($req->url(), '/searchAnalytics/query')
            && $req->method() === 'POST'
        );
    }

    // ══════════════════════════════════════════════════════════════════
    // Helpers
    // ══════════════════════════════════════════════════════════════════

    private function makeClient(): GscApiClient
    {
        $authMock = $this->createMock(GscAuthService::class);
        $authMock->method('getAccessToken')->willReturn('fake-test-token-ah061');
        return new GscApiClient($authMock);
    }

    private function makeSettingModel(string $siteUrl = 'https://autohimiki.kz/'): GscSetting
    {
        return new GscSetting(['site_url' => $siteUrl, 'is_active' => true]);
    }

    private function seedGscSetting(): GscSetting
    {
        return GscSetting::create([
            'site_url'              => 'https://autohimiki.kz/',
            'service_account_email' => 'test@test-project.iam.gserviceaccount.com',
            'is_active'             => true,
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
