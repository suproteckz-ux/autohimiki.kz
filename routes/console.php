<?php

use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;

// Only enable after manual dry-run and one-SKU verification. Plesk schedule:run
// OR a supervisor scheduler, never both. The DB lock also serializes manual runs.
if (config('onec.scheduled', false)) {
    Schedule::command('onec:sync')->everyFiveMinutes()->withoutOverlapping(30);
}

// ════════════════════════════════════════════════════════════════
// Расписание задач autohimiki.kz
// Запускается через: php artisan schedule:work (supervisor)
// ════════════════════════════════════════════════════════════════

// ── ИСПРАВЛЕНИЕ DO-3: Ежедневный бэкап БД ────────────────────
Schedule::call(function () {
    $backupDir = storage_path('backups');

    if (! is_dir($backupDir)) {
        mkdir($backupDir, 0750, true);
    }

    $filename = 'backup_' . now()->format('Y-m-d_H-i-s') . '.sql.gz';
    $filepath = "{$backupDir}/{$filename}";

    $host    = config('database.connections.mysql.host', '127.0.0.1');
    $port    = config('database.connections.mysql.port', '3306');
    $dbname  = config('database.connections.mysql.database');
    $user    = config('database.connections.mysql.username');
    $pass    = config('database.connections.mysql.password');

    // Используем --defaults-extra-file для безопасной передачи пароля
    // (избегаем пароль в аргументах командной строки — виден в ps aux)
    $mycnfContent = "[client]\npassword={$pass}\n";
    $mycnfFile    = tempnam(sys_get_temp_dir(), 'mysql_');
    file_put_contents($mycnfFile, $mycnfContent);
    chmod($mycnfFile, 0600);

    $cmd = sprintf(
        'mysqldump --defaults-extra-file=%s -h%s -P%s -u%s %s | gzip > %s',
        escapeshellarg($mycnfFile),
        escapeshellarg($host),
        escapeshellarg($port),
        escapeshellarg($user),
        escapeshellarg($dbname),
        escapeshellarg($filepath)
    );

    exec($cmd, $output, $exitCode);

    // Удаляем временный файл с паролем
    @unlink($mycnfFile);

    if ($exitCode !== 0 || ! file_exists($filepath)) {
        Log::error("Backup: ошибка создания бэкапа", [
            'exit_code' => $exitCode,
            'file'      => $filepath,
        ]);
        return;
    }

    $size = round(filesize($filepath) / 1024 / 1024, 2);
    Log::info("Backup: создан {$filename} ({$size} MB)");

    // Удаляем бэкапы старше 30 дней
    $deleted = 0;
    foreach (glob("{$backupDir}/backup_*.sql.gz") as $file) {
        if (filemtime($file) < now()->subDays(30)->timestamp) {
            @unlink($file);
            $deleted++;
        }
    }

    if ($deleted > 0) {
        Log::info("Backup: удалено {$deleted} устаревших бэкапов");
    }
})->dailyAt('02:00')
  ->name('db:backup')
  ->withoutOverlapping()
  ->onFailure(function () {
      Log::critical("Backup: задача не выполнена! Требуется ручная проверка.");
  });

// ── Прогрев кэша главной страницы ────────────────────────────
Schedule::call(function () {
    \App\Services\CacheService::forgetHomepage();
    \App\Services\CacheService::homepageCategories();
    \App\Services\CacheService::homepageHits();
    \App\Services\CacheService::homepageNewProducts();
    \App\Services\CacheService::homepageBrands();
})->everyThirtyMinutes()
  ->between('8:00', '22:00')
  ->name('cache:warmup-homepage')
  ->withoutOverlapping();

// ── Сброс кэша sitemap (AH-SEO-06) ───────────────────────────
Schedule::command('sitemap:refresh')
    ->dailyAt('04:00')
    ->name('sitemap:refresh')
    ->withoutOverlapping()
    ->onFailure(function () {
        Log::warning('SEO: sitemap:refresh завершился с ошибкой');
    });

// ── GSC: отправка sitemap (AH-SEO-06) ────────────────────────
Schedule::command('gsc:submit-sitemap')
    ->weeklyOn(1, '04:30') // каждый понедельник 04:30 — после refresh
    ->name('seo:gsc-submit-sitemap')
    ->withoutOverlapping()
    ->onFailure(function () {
        Log::warning('SEO: gsc:submit-sitemap завершился с ошибкой');
    });

// ── Очистка файлов импорта старше 30 дней ────────────────────
Schedule::call(function () {
    $disk   = \Illuminate\Support\Facades\Storage::disk('public');
    $files  = $disk->files('imports');
    $cutoff = now()->subDays(30)->timestamp;
    $deleted = 0;

    foreach ($files as $file) {
        if ($disk->lastModified($file) < $cutoff) {
            $disk->delete($file);
            $deleted++;
        }
    }

    if ($deleted > 0) {
        Log::info("Scheduler: удалено {$deleted} старых файлов импорта");
    }
})->weekly()
  ->sundays()
  ->at('03:00')
  ->name('import:cleanup-files')
  ->withoutOverlapping();

// ── Очистка старых batch-записей импорта ─────────────────────
Schedule::call(function () {
    $count = \App\Models\ImportBatch::where('created_at', '<', now()->subDays(90))
        ->whereNull('source')
        ->where('status', 'done')
        ->count();

    \App\Models\ImportBatch::where('created_at', '<', now()->subDays(90))
        ->whereNull('source')
        ->where('status', 'done')
        ->delete();

    if ($count > 0) {
        Log::info("Scheduler: удалено {$count} старых записей импорта");
    }
})->monthly()
  ->name('import:cleanup-old-batches')
  ->withoutOverlapping();

// ── Мониторинг зависших импортов ──────────────────────────────
Schedule::call(function () {
    $stuck = \App\Models\ImportBatch::where('status', 'processing')
        ->where('started_at', '<', now()->subHours(2))
        ->get();

    foreach ($stuck as $batch) {
        $batch->update([
            'status'      => 'failed',
            'finished_at' => now(),
        ]);
        Log::warning("Scheduler: зависший импорт #{$batch->id} помечен как failed");
    }
})->hourly()
  ->name('import:check-stuck')
  ->withoutOverlapping();

// ════════════════════════════════════════════════════════════════
// SEO модуль (AH-SEO-02)
// ════════════════════════════════════════════════════════════════

// ── GSC: ежедневный инкрементальный синк (02:00 UTC) ─────────
Schedule::command('gsc:sync-incremental')
    ->dailyAt('02:00')
    ->name('seo:gsc-incremental-sync')
    ->withoutOverlapping(30)
    ->onFailure(function () {
        Log::error('SEO: GSC инкрементальный синк завершился с ошибкой');
    });

// ── GSC: восстановление зависших логов (ежечасно) ────────────
// Переводит status=running → interrupted для логов, превысивших
// тип-зависимый TTL (размерные задания: 510 с; batch: 7200 с).
Schedule::command('gsc:recover-stale-logs')
    ->hourly()
    ->name('seo:gsc-recover-stale-logs')
    ->withoutOverlapping(5)
    ->onFailure(function () {
        Log::warning('SEO: gsc:recover-stale-logs завершился с ошибкой');
    });

// ── SEO: первичная генерация для новых товаров (01:00 UTC) ────
// Находит активные товары без meta_title и ставит задания в очередь.
// Товары в наличии получают приоритет. Задания дедуплицируются
// через GenerateProductSeoJob::uniqueId(). Бюджет контролируется внутри задания.
Schedule::command('seo:seed-new-products', ['--limit=50'])
    ->dailyAt('01:00')
    ->name('seo:seed-new-products')
    ->withoutOverlapping(30)
    ->onFailure(function () {
        Log::warning('SEO: seo:seed-new-products завершился с ошибкой');
    });

// ── Обработчик очереди (каждую минуту, всегда, shared-hosting safe) ──
// Нужен для: SyncGscDataJob, GenerateAutopilotReportJob, RunAutopilotCycleJob
// --stop-when-empty: выходит когда очередь пуста
// --max-time=50: выходит через 50 с, чтобы не пересекаться со следующим cron-тиком
Schedule::command('queue:work', ['--queue=default', '--stop-when-empty', '--max-time=50'])
    ->everyMinute()
    ->withoutOverlapping(2);

// Автопилот запускается через очередь — ставим Job напрямую
Schedule::call(function () {
    if (!\App\Models\AutopilotSetting::isEnabled()) return;
    \App\Jobs\RunAutopilotCycleJob::dispatch()->onQueue('default');
})
    ->dailyAt('03:00')
    ->name('seo:autopilot-cycle')
    ->withoutOverlapping(60)
    ->onFailure(function () {
        Log::error('SEO: Автопилот — ежедневный цикл завершился с ошибкой');
    });

// ── SEO Еженедельный ZIP-отчёт (время берётся из настроек автопилота) ───
// Запускается каждую минуту, но реально диспатчит только в нужный день/время.
Schedule::call(function () {
    try {
        $setting = \App\Models\AutopilotSetting::first();
        if (!$setting || !$setting->weekly_report_enabled) return;

        $schedDay  = $setting->weekly_report_day  ?? 'sunday';
        $schedTime = $setting->weekly_report_time ?? '03:30';

        $dayMap = [
            'sunday'    => \Carbon\Carbon::SUNDAY,
            'monday'    => \Carbon\Carbon::MONDAY,
            'tuesday'   => \Carbon\Carbon::TUESDAY,
            'wednesday' => \Carbon\Carbon::WEDNESDAY,
            'thursday'  => \Carbon\Carbon::THURSDAY,
            'friday'    => \Carbon\Carbon::FRIDAY,
            'saturday'  => \Carbon\Carbon::SATURDAY,
        ];
        $targetDay = $dayMap[$schedDay] ?? \Carbon\Carbon::SUNDAY;
        [$targetH, $targetM] = array_map('intval', explode(':', $schedTime . ':00'));

        if (now()->dayOfWeek !== $targetDay) return;
        if (now()->hour !== $targetH || now()->minute !== $targetM) return;

        $to   = now()->subDay()->toDateString();
        $from = now()->subDays(7)->toDateString();

        \App\Jobs\GenerateAutopilotReportJob::dispatch($from, $to)->onQueue('default');
    } catch (\Throwable $e) {
        Log::error('SEO: Ошибка запуска еженедельного отчёта: ' . $e->getMessage());
    }
})
    ->everyMinute()
    ->name('seo:weekly-report')
    ->withoutOverlapping(60);

// ── SEO Autopilot: ежемесячная очистка старых отчётов ────────
Schedule::command('autopilot:prune-reports')
    ->monthly()
    ->at('04:00')
    ->name('seo:prune-autopilot-reports')
    ->withoutOverlapping();

// ── Мониторинг эффективности автопилота ──────────────────────
Schedule::call(function () {
    if (!\App\Models\AutopilotSetting::isEnabled()) return;
    try {
        $monitor = app(\App\Services\Autopilot\EffectivenessMonitor::class);
        $monitor->updateAll();
    } catch (\Throwable $e) {
        Log::warning('SEO: Мониторинг эффективности — ошибка: ' . $e->getMessage());
    }
})
    ->dailyAt('04:00')
    ->name('seo:effectiveness-monitor')
    ->withoutOverlapping(30);

// ── Очистка failed jobs старше 7 дней ────────────────────────
Schedule::call(function () {
    DB::table('failed_jobs')
        ->where('failed_at', '<', now()->subDays(7)->toDateTimeString())
        ->delete();
})->weekly()
  ->name('queue:cleanup-failed')
  ->withoutOverlapping();

// ── Очистка прогресс-кэша завершённых импортов ───────────────
Schedule::call(function () {
    $batches = \App\Models\ImportBatch::whereIn('status', ['done', 'failed'])
        ->where('finished_at', '<', now()->subHours(4))
        ->pluck('id');

    foreach ($batches as $id) {
        \Illuminate\Support\Facades\Cache::forget("import_progress_{$id}");
    }
})->hourly()
  ->name('import:cleanup-progress-cache')
  ->withoutOverlapping();
