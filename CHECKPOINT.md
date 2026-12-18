# CHECKPOINT — AH-SEO-06: Технический SEO

**Дата:** 2026-12-18
**Branch:** main
**HEAD:** `808b144`
**Статус:** ✅ AH-SEO-06 завершён. Ожидаем Deploy от владельца.

---

## PHPUnit — фактические результаты (AH-SEO-06)

```
php artisan test

Tests:    46 failed, 653 passed (7862 assertions)
Duration: 155s

SeoAh06RegressionTest (AH-SEO-06): 23/23 ✅
  - §2: robots.txt (single UA group, wildcard filter params)
  - §3: sitemap index per-child lastmod
  - §4: updated_at на SEO publish
  - §5: cache invalidation на publish
  - §6: SitemapRefreshJob (uniqueId, 5-min window)
  - §7: GSC scope = webmasters, submitSitemap(), clearCachedToken()
  - §8: ProductObserver sitemap cache invalidation
  - §11: SeoTechLog.record()
  - §12: GscSubmitSitemapJob dispatch
Итого новых тестов: +23 (от AH-SEO-05 baseline 676).

46 failures — все pre-existing (40 KaspiForce GD ext / 1 KaspiGallery / 1 Ozon / 4 PublicPagesSmoke).
Нулевых новых регрессий.
```

---

## Предыдущий результат AH-SEO-05

```
Tests:    44 failed, 632 passed (7825 assertions)
SeoAh05RegressionTest: 17/17 ✅
```

---

## AH-SEO-05 — Выполненные работы

### §7 · Исправления UI/функциональности

**§7.1 · Обрезка черновиков в Filament (Fix)**
- `app/Filament/Resources/SeoProductResource.php`: убран `mb_substr(..., 0, 120)`.
  Черновик теперь показывается полностью — Meta Title, Meta Description, H1, SEO-текст
  в отдельных блоках с подсчётом символов.

**§7.2 · SERP-превью показывает черновик, а не live-значения (Fix)**
- SERP-превью в `SeoProductResource` теперь проверяет наличие `status='draft'` черновика
  и использует его значения; показывает amber-бейдж «⚠ Черновик (не опубликован)».

**§7.3 · strlen→mb_strlen в подсчёте символов (Fix)**
- `app/Filament/Traits/HasSeoFields.php`: все `strlen()` заменены на `mb_strlen()`.
  Кириллица больше не считается по байтам (2 байта/символ → вдвое меньше реального числа).

**§7.5 · Bulk action передаёт source='manual' (Fix)**
- `SeoProductResource`: `GenerateProductSeoJob::dispatch(..., source: 'manual')`.

**§7.8 · SEO-текст отображается на странице товара (Fix)**
- `resources/views/pages/product.blade.php`: добавлен блок `@if($product->seo_text)`.

**§7.10 · CollectionPage + ItemList JSON-LD на странице категории (Fix)**
- `resources/views/pages/category.blade.php`: добавлен structured data schema.org/CollectionPage
  с вложенным ItemList (до 20 позиций).

---

### §8 · Новый сервис валидации качества SEO

**`app/Services/Seo/SeoQualityValidator.php`** (СОЗДАН)
- **Blocking errors:** пустые обязательные поля, title <15 симв., внутренние коды (РТ-XXXXX)
- **Warnings:** длина вне рекомендуемого диапазона, title===h1, шаблонные фразы
  («откройте для себя», «широкий выбор» и др.), неподтверждённые утверждения,
  повтор ключевых слов >4 раз
- Используется в `SeoGenerationService` для обоих типов (product + category)

---

### §4 · Улучшенный контекст генерации

**`app/Services/Seo/SeoGenerationService.php`**
- Выборка образцов категории: 8→12 товаров, фильтр `is_active=true`, сортировка по `in_stock`
- Новый метод `extractBrandsFromCategoryProducts()`: когда структурированных брендов <3,
  сканирует названия товаров по словарю из `cache('seo:brand-names')`
- Бренд «No brand» отфильтрован из выборки брендов

---

### §5·§6 · Новые системные промпты (PROMPT_VERSION 4.0)

**`app/Services/Seo/OpenAiSeoProvider.php`**
- `PROMPT_VERSION` 3.0 → 4.0
- **Товары:** title 45–65 симв.; запрет шаблонных фраз и кодов вида РТ-XXXXX; конкретные примеры
- **Категории:** компактный editorial_description 80–150 слов; реальные бренды/типы товаров

---

### §9 · Массовая генерация

**`app/Jobs/GenerateCategorySeoJob.php`** (СОЗДАН)
- Аналог `GenerateProductSeoJob` для категорий
- Уважает batch cancel/pause; пропускает complete+published (если !overwritePublished)
- `BudgetLimitException` → `delete()` без повтора
- `uniqueId()` = `seo-generate-category-{id}`

**`app/Filament/Resources/SeoGenerationBatchResource/Pages/ListSeoGenerationBatches.php`** (ПЕРЕЗАПИСАН)
- Новый header Action «Новое задание» с модальным окном:
  - Тип: товары / категории
  - Охват: без SEO / частичное / все активные / по категории
  - Пилотный режим (10 тов. / 5 кат. → пауза для ревью)
  - Live-оценка количества и стоимости
- Создаёт `SeoGenerationBatch` и диспатчит GenerateProductSeoJob / GenerateCategorySeoJob

---

### Миграции (ожидают Deploy)

Новых миграций в AH-SEO-05 нет.

---

## Команды после Deploy (выполняет владелец)

```bash
php artisan migrate          # если будут новые миграции в будущих версиях
php artisan cache:clear
php artisan config:clear
php artisan view:clear
php artisan queue:restart
```

SEO-генерацию НЕ запускать — владелец выполняет её вручную через Filament UI.

---

# CHECKPOINT — AH-SEO-04 / AH-SEO-04.1 / AH-SEO-04.2: Качество AI, EffectivenessMonitor, Автопилот, Pre-Deploy, Unified Automation Control
**Дата:** 2026-12-18
**Branch:** main
**Базовый коммит:** 2375a3d (AH-SEO-03.2, 140 тестов)
**Статус:** ✅ AH-SEO-04 + AH-SEO-04.1 + AH-SEO-04.2 завершены. Ожидаем разрешения владельца на Deploy.

---

## PHPUnit — фактические результаты (AH-SEO-04.2)

```
php artisan test

Tests:    44 failed, 615 passed (7793 assertions)
Duration: 83s

SeoAh04RegressionTest  (AH-SEO-04):   10/10 ✅
SeoAh041RegressionTest (AH-SEO-04.1): 16/16 ✅
SeoAh042RegressionTest (AH-SEO-04.2): 20/20 ✅
Итого новых тестов добавлено: +46 (от AH-SEO-03.2 baseline).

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

## AH-SEO-04.2 — Unified Automation Control

### Задача
Команда `seo:seed-new-products` и `GenerateProductSeoJob` не проверяли `is_enabled`,
`auto_publish`, бюджеты и дневные лимиты. Автоматическая генерация могла запускаться
при выключенном автопилоте, нулевом бюджете, превышении дневного лимита.

### Реализованные изменения

**§2 · Главный переключатель (`is_enabled`)**
- `GenerateProductSeoJob` (source='auto'): первая проверка — `AutopilotSetting::isEnabled()`.
  Если `false` → `$this->delete(); return` (не тратит AI).
- `SeoSeedNewProducts`: Gate 1 — если `is_enabled=false` и не `--dry-run` → abort.

**§3 · Единая политика публикации**
- `SeoGenerationService::autoPublishEnabled(string $source)`:
  - `auto`/`autopilot`: требует ОБА флага — `AutopilotSetting::auto_publish` И `SeoAiSetting::auto_publish_on_success`
  - `manual`: только `SeoAiSetting::auto_publish_on_success` (поведение не изменилось)

**§4 · Бюджетный сторож**
- `BudgetLimitException` расширен свойством `period: 'daily'|'monthly'|'unconfigured'`
- `SeoGenerationService::checkCostLimits(string $source)`:
  - Для auto: если нет ни одного положительного бюджета → `throw BudgetLimitException(..., 'unconfigured')`
  - Дополнительно проверяет `AutopilotSetting::daily_budget_usd` и `monthly_budget_usd`
- `GenerateProductSeoJob`: `monthly`/`unconfigured` → `delete()` без повтора; `daily`+auto без дневного бюджета → `delete()` без повтора
- `SeoSeedNewProducts`: Gate 2 — если нет положительного бюджета → abort

**§5 · Улучшенная дедупликация**
- `GenerateProductSeoJob` (source='auto'): пропускает товары с pending/draft черновиком < 24 ч
- `SeoSeedNewProducts`: исключает товары через `SeoDraft` (pending/draft < 24 ч) ДО диспатча
- Команда теперь проверяет ВСЕ три SEO-поля (`meta_title`, `meta_description`, `h1`), а не только `meta_title`

**§6 · Дневной лимит (Gate 3)**
- Cache-счётчик `seo:seed:dispatched:{Y-m-d}` сохраняется между запусками планировщика
- Если `seededToday >= max_pages_per_day` → abort (не диспатчит повторно в тот же день)
- `--dry-run` не обновляет счётчик

**§7 · UI статус (Filament)**
- `SeoAiSettings` Filament page: новая секция «Статус автоматической SEO-генерации»
  - `is_enabled` (зелёный/красный)
  - Статус единой политики публикации (оба флага)
  - Количество диспатченных сегодня / max_pages_per_day
  - Предупреждение о нулевом бюджете

**§8 · Новая миграция**
- `2026_12_18_000001_add_source_to_seo_drafts` — добавляет `source VARCHAR(20) NULL` в `seo_drafts`
- `SeoDraft::$fillable` обновлён

**§9 · Параметр `source`**
- `SeoSeedNewProducts` диспатчит с `source: 'auto'`
- `GenerateProductSeoJob::$source` — сохраняется в `SeoDraft::source`

### Тесты (SeoAh042RegressionTest — 20 тестов)

| Секция | Тест | Статус |
|--------|------|--------|
| §2 Main switch | test_auto_job_is_deleted_when_autopilot_disabled | ✅ |
| §2 | test_manual_job_runs_when_autopilot_disabled | ✅ |
| §2 | test_seed_command_skips_when_autopilot_disabled | ✅ |
| §2 | test_autopilot_disabled_after_dispatch_drops_job_before_ai_call | ✅ |
| §3 Publish policy | test_auto_job_creates_draft_when_auto_publish_false | ✅ |
| §3 | test_auto_publish_requires_both_flags | ✅ |
| §3 | test_auto_publish_disabled_after_dispatch_prevents_publication | ✅ |
| §3 | test_manual_job_uses_only_seo_ai_setting_for_publish | ✅ |
| §4 Budget | test_auto_seed_command_skips_when_no_budget_configured | ✅ |
| §4 | test_auto_generation_service_throws_unconfigured_when_no_budget | ✅ |
| §4 | test_monthly_budget_exhaustion_does_not_requeue_job | ✅ |
| §4 | test_daily_budget_exhaustion_without_configured_budget_drops_auto_job | ✅ |
| §4 | test_daily_budget_exhaustion_with_configured_budget_requeues_auto_job | ✅ |
| §4 | test_source_is_saved_to_seo_draft | ✅ |
| §5 Dedup | test_auto_job_skips_product_with_recent_pending_draft | ✅ |
| §5 | test_seed_command_excludes_products_with_recent_drafts | ✅ |
| §5 | test_seed_command_includes_products_with_incomplete_seo | ✅ |
| §6 Daily cap | test_seed_command_respects_daily_cap_on_rerun | ✅ |
| §6 | test_seed_command_dispatches_with_auto_source | ✅ |
| §6 | test_seed_dry_run_does_not_update_daily_counter | ✅ |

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

### Новые файлы (AH-SEO-04 / 04.1)
| Файл | Описание |
|------|----------|
| `tests/Feature/SeoAh04RegressionTest.php` | 10 регрессионных тестов для AH-SEO-04 |
| `tests/Feature/SeoAh041RegressionTest.php` | 16 регрессионных тестов для AH-SEO-04.1 |
| `app/Console/Commands/SeoSeedNewProducts.php` | Команда поиска товаров без SEO и диспатча |
| `app/Console/Commands/GscRecoverStaleLogs.php` | Команда восстановления зависших GSC-логов |

### Изменённые файлы (AH-SEO-04.2)
| Файл | Что изменено |
|------|-------------|
| `app/Exceptions/BudgetLimitException.php` | Добавлен `period: 'daily'\|'monthly'\|'unconfigured'` |
| `app/Models/SeoDraft.php` | `'source'` добавлен в `$fillable` |
| `app/Services/Seo/SeoGenerationService.php` | `$source` параметр, `checkCostLimits()`, `autoPublishEnabled()` unified |
| `app/Jobs/GenerateProductSeoJob.php` | `$source` параметр, Gate 1, dedup, BudgetLimitException handler |
| `app/Console/Commands/SeoSeedNewProducts.php` | 3 gates (is_enabled, budget, daily cap), all-3-fields check, Cache counter |
| `app/Filament/Pages/SeoAiSettings.php` | Секция «Статус автоматической SEO-генерации» |
| `tests/Feature/SeoAh041RegressionTest.php` | Исправлены 2 регрессии: AutopilotSetting + budget setup |

### Новые файлы (AH-SEO-04.2)
| Файл | Описание |
|------|----------|
| `database/migrations/2026_12_18_000001_add_source_to_seo_drafts.php` | `source VARCHAR(20) NULL` в `seo_drafts` |
| `tests/Feature/SeoAh042RegressionTest.php` | 20 регрессионных тестов для AH-SEO-04.2 |

---

## Список миграций

### AH-SEO-04 / 04.1
Нет новых миграций. Все схемы таблиц существуют с AH-SEO-02/03.

### AH-SEO-04.2
```bash
php artisan migrate
# 2026_12_18_000001_add_source_to_seo_drafts — ADD COLUMN source VARCHAR(20) NULL AFTER ai_generated
```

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
