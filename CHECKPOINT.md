# CHECKPOINT — AH-SEO-04 / AH-SEO-04.1: Качество AI, EffectivenessMonitor, Автопилот, Pre-Deploy
**Дата:** 2026-12-18
**Branch:** main
**Базовый коммит:** 2375a3d (AH-SEO-03.2, 140 тестов)
**Статус:** ✅ AH-SEO-04 + AH-SEO-04.1 завершены. Ожидаем разрешения владельца на Deploy.

---

## PHPUnit — фактические результаты (AH-SEO-04.1)

```
php artisan test

Tests:    44 failed, 595 passed (7756 assertions)
Duration: 82s

SeoAh04RegressionTest  (AH-SEO-04):   10/10 ✅
SeoAh041RegressionTest (AH-SEO-04.1): 16/16 ✅
Итого новых тестов добавлено: +26 (от AH-SEO-03.2 baseline).

44 existing failures — все pre-existing (подтверждено в AH-SEO-03.2 CHECKPOINT):
  - KaspiForceRefreshApiTest (GD extension not installed)
  - KaspiGalleryRegressionTest (GD extension not installed)
  - OzonExportTest (pre-existing)
  - PublicPagesSmokeTest (pre-existing)
```

---

## AH-SEO-04.1 — Выполненные работы

### §2 · GSC hung-log recovery: type-aware thresholds

**Проблема:** `markStaleSyncLogs` использовал единый `LOCK_TTL=7200s` для всех типов.
Dimension jobs (`page_stats`, `query_stats`, `page_query`, `daily`, `country`, `device`)
имеют `JOB_LOCK_TTL=330s` — зависшие логи не выявлялись часами.

**Исправление:** `app/Services/Gsc/GscSyncService.php`
- Добавлены `DIMENSION_TYPES` и `DIM_STALE_TTL = JOB_LOCK_TTL + 180 = 510s`
- Два раздельных UPDATE: dimension types → 510s, batch types → 7200s

**Команда:** `app/Console/Commands/GscRecoverStaleLogs.php`
- `gsc:recover-stale-logs {--setting-id=} {--dry-run}`
- Поддержка dry-run для безопасного аудита

**Scheduler:** `routes/console.php` — `->hourly()->withoutOverlapping(5)`

**Тесты (SeoAh041RegressionTest):**
- `test_dimension_job_logs_are_marked_interrupted_after_510_seconds` ✅
- `test_batch_type_logs_use_long_7200s_threshold_not_dim_threshold` ✅
- `test_all_six_dimension_types_use_short_threshold` ✅
- `test_recover_stale_logs_command_marks_hung_logs_and_reports_count` ✅
- `test_recover_stale_logs_dry_run_does_not_update_db` ✅

---

### §3 · Новые товары без SEO: seo:seed-new-products

**Решение:** Новая команда `app/Console/Commands/SeoSeedNewProducts.php`
- Выбирает активные товары с `meta_title IS NULL OR ''`
- Сортировка: `in_stock DESC, id DESC` (товары в наличии получают приоритет)
- Диспатчит `GenerateProductSeoJob($productId, overwritePublished: false)`
- Дедупликация через `uniqueId()` самого Job
- `{--limit=50}` и `{--dry-run}` флаги

**Scheduler:** `routes/console.php` — `->dailyAt('01:00')` (до автопилота в 03:00)

**Тесты:**
- `test_seed_new_products_dispatches_jobs_for_products_with_empty_meta_title` ✅
- `test_seed_new_products_dry_run_does_not_dispatch_jobs` ✅
- `test_seed_new_products_instock_products_listed_before_oos` ✅

---

### §4 · Защита SEO при обновлениях из 1С

**Аудит:** `PriceStockUpdater::planRow()['after']` содержит ТОЛЬКО `price`, `quantity`, `in_stock`.
SEO-поля (`meta_title`, `meta_description`, `h1`, `seo_text`) никогда не обновляются ни через
`processChunk`, ни через `applyMissing`.

**Тесты:**
- `test_onec_price_update_does_not_touch_seo_fields` ✅
- `test_onec_in_stock_zero_does_not_erase_seo` ✅
- `test_onec_planrow_after_contains_only_commercial_fields` ✅

---

### §5 · Автопилот lifecycle: pre-analysis

**Проверено:** `SeoOpportunityAnalyzer::loadRecentlyChanged()` фильтрует страницы с
`status=published` и `published_at >= now()->subDays(min_days_between_changes)`.
`auto_publish` и `is_enabled` — независимые флаги в `AutopilotSetting`.

**Тесты:**
- `test_autopilot_pre_analysis_excludes_recently_changed_pages` ✅
- `test_autopilot_auto_publish_flag_distinct_from_is_enabled` ✅

---

### §6 · ZIP-отчёт: полнота и корректность MANIFEST.json

**Проверено:** `WeeklyReportExporter::generate()` создаёт ровно 20 файлов.
`AI_USAGE.csv` имеет `scope='period'` и `complete=true` даже при 0 вызовов AI.
В архиве нет секретов (ключей API, паролей).

**Тесты:**
- `test_zip_report_contains_all_20_expected_files` ✅
- `test_zip_manifest_has_correct_period_and_ai_usage_scope` ✅
- `test_zip_manifest_no_api_key_or_secrets_in_archive` ✅

---

### §7 · .gitkeep файлы восстановлены

`storage/framework/cache/.gitkeep`, `storage/framework/testing/.gitkeep`,
`storage/framework/views/.gitkeep` — восстановлены после случайного удаления.

---

## AH-SEO-04 — Исправленные проблемы

### P0-1 · `BindingResolutionException` для `SeoAiProvider` в production

**Причина:**
`AppServiceProvider::register()` был пустым — `SeoAiProvider` интерфейс не был связан ни
с каким конкретным классом. В production при вызове `app(SeoAiProvider::class)` Laravel
бросал `BindingResolutionException`.

**Исправление:** `app/Providers/AppServiceProvider.php`
```php
public function register(): void
{
    $this->app->bind(SeoAiProvider::class, OpenAiSeoProvider::class);
}
```

**Тест:** `test_seo_ai_provider_binding_is_registered`,
`test_openai_seo_provider_implements_seo_ai_provider` ✅

---

### P0-2 · SKU, бренд, GSC-данные не передавались в AI для генерации продуктового SEO

**Причина:**
`SeoGenerationService::doGenerateForProduct()` не выбирал `sku`, `in_stock`, `quantity`,
`brand_id` из базы. Промпт AI не содержал ни артикула, ни GSC-статистики, ни статуса
наличия — AI генерировал SEO "вслепую", без привязки к конкретному товару.

**Исправление:** `app/Services/Seo/SeoGenerationService.php`
- SQL SELECT расширен: добавлены `p.slug`, `p.sku`, `p.in_stock`, `p.quantity`, `p.brand_id`
- Бренд: извлекается через `brand_id` → JOIN, с fallback `extractBrandFromText()` по regex из таблицы `brands` (возвращает только однозначные совпадения, cached 3600s)
- GSC: новый метод `loadGscDataForProduct()` — запрашивает `gsc_page_stats` + `gsc_page_query_stats` за 28 дней для этого товара
- В `$productData` теперь: `sku`, `brand_source`, `in_stock`, `quantity`, `gsc_stats`, `gsc_queries`

**Промпт:** `app/Services/Seo/OpenAiSeoProvider.php` — `buildProductPrompt()`:
- Добавлены секции: SKU, статус наличия, GSC-статистика, GSC-запросы
- System prompt усилен блоком "ОБЯЗАТЕЛЬНОЕ СОХРАНЕНИЕ ДАННЫХ ТОВАРА": сохранять бренд, SKU, технические характеристики (вязкость, объём, допуски), не добавлять несуществующие свойства

**Тест:** `test_generate_for_product_includes_sku_in_draft` ✅

---

### P0-3 · Причина отклонения не передавалась на повтор при retry

**Причина:**
Интерфейс `SeoAiProvider` и все его реализации не принимали `$rejectionReason`.
При автоматическом повторе генерации AI не знал, почему предыдущая попытка была
отклонена, и мог повторить ту же ошибку.

**Исправление:**
- `app/Services/Seo/SeoAiProvider.php` — оба метода интерфейса получили `?string $rejectionReason = null`
- `app/Services/Seo/OpenAiSeoProvider.php` — `buildProductPrompt()` и `buildCategoryPrompt()` получают `$rejectionReason`; при наличии — добавляется секция в конце промпта
- `app/Services/Seo/MockSeoAiProvider.php` — сигнатуры обновлены
- `app/Services/Seo/SeoGenerationService.php` — `generateForProduct($id, $overwrite, $cancelCheck, $rejectionReason)` передаёт причину в AI

**Тест:** `test_mock_provider_accepts_rejection_reason_without_error`,
`test_generation_service_accepts_rejection_reason_parameter` ✅

---

### P0-4 · `EffectivenessMonitor` заполнял checkpoint до прихода GSC-данных

**Причина:**
`fillCheckpoint()` не проверял, дошли ли данные GSC до конца окна checkpoint.
Данные Google Search Console приходят с лагом ~2 дня. Checkpoint cp7 мог заполниться
через 7 дней после публикации — но GSC данные за дни 6–7 ещё не пришли.
Запись нулей вместо реальных данных искажала все последующие решения.

Дополнительные проблемы:
- `updateStatus()` мог объявить `negative` на основании cp7 (слишком ранно — только 7 дней)
- `SUM()` без строк в MySQL возвращает `NULL`, но код записывал `0`
- Окно было "последние 7 дней" (rolling), а не "первые 7 дней после публикации" (накопительное)

**Исправление:** `app/Services/Autopilot/EffectivenessMonitor.php` — полная переработка:
- **GSC date guard**: `getLastGscDate()` → если GSC max < checkpoint window end → skip (вернуть false, попробовать в следующий run)
- **Накопительное окно**: `wFrom = published + 1`, `wTo = published + N days - GSC_LAG_DAYS (2)`
- **Null vs 0**: `$hasData = $row !== null && $row->impressions !== null`; пишет NULL если нет данных
- **cp7 всегда monitoring**: только cp14+ может производить вердикт
- **Negative только cp28+**: с достаточным числом показов (`MIN_IMPRESSIONS_FOR_SIGNAL = 20`)
- **Equal-duration baseline**: `queryBaseline()` запрашивает N дней до публикации из `gsc_page_stats`

**Тесты:**
- `test_effectiveness_monitor_skips_checkpoint_when_gsc_data_lags` ✅
- `test_effectiveness_monitor_writes_null_impressions_when_url_missing_from_gsc` ✅
- `test_effectiveness_monitor_cp7_alone_keeps_status_monitoring` ✅
- `test_effectiveness_monitor_cp14_produces_neutral_on_flat_performance` ✅

---

### P1-1 · `SeoOpportunityAnalyzer` не учитывал наличие товара в приоритизации

**Причина:**
`runScenariosForPage()` вычислял `priorityScore` без учёта `in_stock`/`quantity`.
Товары в наличии и снятые с продажи получали одинаковый приоритет при прочих равных.
Оптимизировать SEO страницы товара, которого нет в наличии — менее ценно.

**Исправление:** `app/Services/Autopilot/SeoOpportunityAnalyzer.php`
- Новый метод `resolveInStockMultiplier(entityType, entityId): float`
  - Для `entity_type='product'`: запрашивает `in_stock` и `quantity` из таблицы `products`
  - In-stock (`in_stock=1` или `quantity > 0`) → 1.2×
  - OOS → 1.0×
  - Не-продукт (категория) → 1.0×
  - При ошибке → 1.0× (graceful fallback)
- Мультипликатор применяется к `scenarioWeight` во всех сценариях A/B/C/D

**Тест:** `test_opportunity_analyzer_boosts_instock_product_priority` ✅

---

### P1-2 · ZIP-отчёт: `AI_USAGE.csv` помечался как `scope: full_history` в манифесте

**Причина:**
`WeeklyReportExporter::toCsv()` всегда записывал `'scope' => 'full_history'` вне
зависимости от контекста. `AI_USAGE.csv` содержит только данные за текущий период,
поэтому при 0 вызовов AI за период `MANIFEST.json` показывал `complete: false` —
вводил в заблуждение.

**Исправление:** `app/Services/Autopilot/WeeklyReportExporter.php`
- `toCsv(headers, rows, filename, $scope = 'full_history')` — добавлен параметр `$scope`
- `exportAiUsageStr()` теперь передаёт `'period'`

---

## Новые и изменённые файлы

### Изменённые файлы
| Файл | Что изменено |
|------|-------------|
| `app/Providers/AppServiceProvider.php` | Binding `SeoAiProvider → OpenAiSeoProvider` |
| `app/Services/Seo/SeoAiProvider.php` | `?string $rejectionReason` в интерфейсе |
| `app/Services/Seo/SeoGenerationService.php` | SKU/brand/in_stock/GSC в `$productData`; `loadGscDataForProduct()`; `extractBrandFromText()` |
| `app/Services/Seo/OpenAiSeoProvider.php` | SKU/GSC в промпт; rejection reason; усиленный system prompt |
| `app/Services/Seo/MockSeoAiProvider.php` | Обновлены сигнатуры; SKU в mock-описании |
| `app/Services/Autopilot/EffectivenessMonitor.php` | Полная переработка (GSC guard, null/0, cp14 primary) |
| `app/Services/Autopilot/SeoOpportunityAnalyzer.php` | `resolveInStockMultiplier()` + применение к сценариям A/B/C/D |
| `app/Services/Autopilot/WeeklyReportExporter.php` | `toCsv()` принимает `$scope`; AI_USAGE.csv → 'period' |

### Новые файлы
| Файл | Описание |
|------|----------|
| `tests/Feature/SeoAh04RegressionTest.php` | 8 регрессионных тестов для AH-SEO-04 |

---

## Список миграций

AH-SEO-04 не добавляет новых миграций. Все схемы таблиц существуют с AH-SEO-02/03.

---

## Команды Deploy (после git pull на production)

```bash
# 1. Очистить кэш конфигурации
php artisan config:clear
php artisan cache:clear
php artisan view:clear

# 2. Убедиться, что нет отложенных миграций
php artisan migrate:status

# 3. Проверить очередь (должна работать)
php artisan schedule:list
```

---

## Сценарий продакшн-приёмки

| Шаг | Проверка | Ожидаемый результат |
|-----|----------|---------------------|
| 1 | `php artisan tinker` → `app(SeoAiProvider::class)` | Экземпляр `OpenAiSeoProvider` без ошибки |
| 2 | Генерация SEO для конкретного товара с SKU | В черновике `meta_description` содержит артикул |
| 3 | `/admin/seo-autopilot` → Статус мониторинга | Страницы с cp7 показывают `monitoring`, не `neutral/negative` |
| 4 | Просмотр autopilot opportunities для OOS и in-stock товаров | In-stock имеют более высокий `priority_score` |
| 5 | Запуск `EffectivenessMonitor` вручную (если GSC данные актуальны) | Нет ложного `negative` на 7-дневных чекпойнтах |

---

## Ограничения и решения не входящие в AH-SEO-04

- Автопилот остаётся выключенным — только владелец включает вручную
- Настройки бюджетов и аналитические пороги не изменялись
- Kaspi-парсер не затронут
- NetBazar не затронут
- JSON-LD/structured data (Section 8 ТЗ): аудит показал, что Filament не управляет
  JSON-LD напрямую; схема уже определена в Blade-шаблонах (вне scope этого задания)
- Production базу данных не изменяли — все изменения только в коде
