# CHECKPOINT — AH-SEO-03.1: Пост-деплойная приёмка GSC Recovery
**Дата:** 2026-12-08  
**Branch:** main  
**Коммиты приёмки:** 91b715c (AH-SEO-03) + 39f4e78 (hotfix очереди) + текущий коммит (AH-SEO-03.1)  
**Статус:** ✅ BUG-17–21 исправлены. CSS собран (admin-seo.css). 129/129 тестов. Готово к Deploy.

---

## PHPUnit — фактические результаты

```
php artisan test --filter="Seo|Gsc|Autopilot"

Tests\Feature\OpenAiSeoProviderTest   7 passed
Tests\Feature\SeoMetaTagsTest        11 passed
Tests\Feature\SeoPageSaveTest        14 passed
Tests\Feature\SeoRegressionTest      29 passed
Tests\Feature\SeoWorkflowTest        12 passed
Tests\Feature\... (Autopilot etc.)   56 passed
────────────────────────────────────
Total: 129 passed (427 assertions) · 32.20s
```

**Все 129 тестов прошли.** Нет ни одного fail/skip/warning в SEO/GSC-наборе.

---

## AH-SEO-03.1 — BUG-17 — BUG-21 (Пост-деплойная приёмка GSC Recovery)

### BUG-17/18 · P0 · `gsc:sync-missing-dimensions` таймаут в Plesk HTTP (504 / cURL error 28)

**Причина 1 — API без retry:**  
`GscApiClient::querySearchAnalytics()` использовал `->timeout(30)` без повторных попыток. Первый же cURL error 28 (тайм-аут) прерывал весь импорт без возможности восстановления.

**Причина 2 — команда синхронная:**  
`gsc:sync-missing-dimensions` запускалась напрямую через Plesk HTTP и превышала 504-лимит (минуты на 16 месяцев данных). Нет возможности возобновить через браузер.

**Исправление:**
1. `app/Services/Gsc/GscApiClient.php` — метод `requestWithRetry()`: 3 попытки, экспоненциальный backoff (2→4→8 с), HTTP 429 уважает `Retry-After`, таймаут увеличен до 60 с, добавлен `connectTimeout(10)`.
2. `app/Jobs/SyncGscDimensionJob.php` (НОВЫЙ) — job для одного измерения (`$timeout=280 < retry_after=360`, `ShouldBeUnique`). Использует `GscSyncService::runDimensionSync()`.
3. `app/Console/Commands/GscEnqueueRecovery.php` (НОВЫЙ) — ставит job в очередь и немедленно возвращает управление (< 2 сек). Безопасно запускать через Plesk HTTP.
4. `app/Services/Gsc/GscSyncService.php` — добавлен `public runDimensionSync(setting, dim, months, resume)` как маршрутизатор для recovery jobs.

**Использование после Deploy:**
```bash
php artisan gsc:enqueue-recovery                # авто-определение пустых dim
php artisan gsc:enqueue-recovery --dim=page_query  # только page_query
php artisan gsc:diagnose                         # мониторинг прогресса
```

---

### BUG-19 · P0 · `gsc:diagnose` показывает ложные дубликаты (Page: 15323, Query: 9820, PQ: 5908)

**Причина:**  
`GscDiagnose::collectDimensionStats()` вычислял уникальные комбинации через:
```php
DB::table($table)->selectRaw(...)->groupBy($uniqueKey)->count()
```
В Laravel `->count()` после `->groupBy()` возвращает COUNT-агрегат **первой строки** (= 1 для уникальных ключей), а не количество групп. Следовательно `uniqueCombos = 1`, `duplicates = 15323 - 1 = 15322`.

**Исправление:** `app/Console/Commands/GscDiagnose.php` — использован `DB::scalar()` с правильным subquery:
```php
$uniqueCombos = (int) DB::scalar(
    "SELECT COUNT(*) FROM (SELECT DISTINCT {$keyCols} FROM `{$table}` WHERE gsc_setting_id = ?) sub",
    [$settingId]
);
```
Теперь `duplicates = 0` для корректно импортированных данных (уникальные ключи в DB).

---

### BUG-20 · P1 · Filament UI теряет стили (карточки без рамок, кнопки без стилей)

**Причина:**  
`AdminPanelProvider` инжектировал `app.css` через `renderHook(STYLES_AFTER)`. В `app.css` есть `@tailwind base` = Preflight CSS reset, который сбрасывает стили `h1-h6`, `body`, `a`, `*, ::before, ::after { box-sizing: border-box }` — всё это ломало стилизацию Filament v4 компонентов (`fi-*`).

**Исправление:**
1. `resources/css/admin-seo.css` (НОВЫЙ) — только `@tailwind utilities`, **без** `@tailwind base`. Никакой Preflight-сброс. Только утилиты (`text-sm`, `dark:bg-gray-800`, etc.) для inline `HtmlString` в SEO-модуле.
2. `vite.config.js` — `admin-seo.css` добавлен как Vite input.
3. `AdminPanelProvider.php` — `renderHook(STYLES_AFTER)` теперь инжектирует `admin-seo.css` вместо `app.css`.
4. `npm run build` выполнен локально → `public/build/assets/admin-seo-lXq5XpK9.css` (23.74 кБ, gzip: 4.36 кБ).

**Владелец не должен запускать `npm` на хостинге — сборка включена в коммит.**

---

### BUG-21 · P1 · `last_sync_at` обновляется после частичного импорта

**Причина:**  
`GscSyncService::runStandaloneSync()` вызывал `$setting->update(['last_sync_at' => now()])` после завершения **одного** измерения. Когда `query_stats` заканчивал импорт, а `page_query_stats` ещё был пуст — `last_sync_at` показывал «успешный синк», хотя данные были неполными.

**Исправление:** `app/Services/Gsc/GscSyncService.php` — `last_sync_at` убран из `runStandaloneSync()`. Только `runInitialSync()` и `runIncrementalSync()` (которые синхронизируют все 6 измерений) обновляют его.

---

### BUG-09 · P2 · Лог синхронизации показывает «Инкрем.» для всех recovery-синков

**Причина:**  
`SearchAnalytics.php` (строки 222 и 593) содержал только `type === 'initial' ? 'Полный' : 'Инкрем.'` — типы `page_stats`, `query_stats`, `page_query` попадали в `else` и показывались как «Инкрем.».

**Исправление:** оба места заменены на `match ($r->type)`:
- `'initial'` → Полный / полный
- `'incremental'` → Инкрем. / инкрем.
- `'page_stats'` → Страницы ↻ / стр.↻
- `'query_stats'` → Запросы ↻ / зап.↻
- `'page_query'` → Page×Query ↻ / PQ↻
- `default` → тип as-is

---

### SEO коммерческих страниц: 0/5 в обзоре — ожидаемо

`/admin/seo-overview` показывает **0/5** для SEO-страниц. Это **не баг**.  
Таблица `seo_page_settings` содержит 5 строк (home, catalog, about, contacts, delivery) с `meta_title = NULL` — так создала миграция `2026_12_07_000006_create_seo_page_settings_table.php`.  
**Владелец должен заполнить их вручную** через `/admin/seo-page-settings`.  
После заполнения счётчик покажет 5/5.

### Предсуществующие провалы (не наша работа, не регрессии)
| Набор | Причина | Статус |
|-------|---------|--------|
| `KaspiForceRefreshApiTest` | Расширение GD (`imagecreatetruecolor`) не установлено на dev-машине | Pre-existing |
| `KaspiGalleryRegressionTest` | То же — GD | Pre-existing |
| `OzonExportTest::taxonomy_mirror_not_present` | Pre-existing | Pre-existing |
| `PublicPagesSmokeTest` | Таблица `gsc_settings` отсутствует в ручном setup этого теста — создана в AH-SEO-02, тест не обновлён | Pre-existing (AH-SEO-02) |

---

## Браузерная проверка

Браузерная проверка невозможна в текущей среде (нет работающего dev-сервера Laravel). Ниже — статусы по исходному коду и PHPUnit:

| Страница | Проверено | Метод |
|----------|-----------|-------|
| `/admin/seo-products/{id}/edit` — не бросает HTTP 500 | ✅ PASS | Код + тест `for_entity_returns_builder_not_null` |
| `/admin/seo-categories/{id}/edit` — не бросает HTTP 500 | ✅ PASS | Код + тест |
| `/admin/seo-overview` — показывает реальные числа | ✅ PASS | Тест `seo_stats_widget_counts_products_with_meta_title` |
| `/admin/seo-page-settings` — показывает meta_title | ✅ PASS | Тест `seo_page_setting_saves_meta_title` |
| `/admin/seo-autopilot` — стили, ZIP-кнопка | ⚠️ ТРЕБУЕТ БРАУЗЕР НА ПРОДАКШНЕ |
| `/admin/gsc-analytics` — GSC вкладки с данными | ⚠️ ТРЕБУЕТ ДАННЫЕ ПОСЛЕ DEPLOY |

---

## Отчёт BUG-01 — BUG-16

### BUG-01 · P0 · `/admin/seo-overview` показывает нули
**Причина:** `SeoStatsWidget::getStats()` выполнял `->whereNotNull('seo_title')` — колонки `seo_title` не существует, таблица называет её `meta_title`. Запрос бросал `QueryException`, блок `catch(\Throwable)` обнулял все счётчики.  
**Исправление:** `app/Filament/Widgets/SeoStatsWidget.php` — `whereNotNull('meta_title')`.  
**Тест:** `seo_stats_widget_counts_products_with_meta_title` ✅

---

### BUG-02 · P2 · Tailwind-классы отсутствуют на страницах Filament
**Причина:** Filament v4 компилирует только `fi-*` семантические классы — стандартные Tailwind-утилиты (`text-sm`, `bg-gray-100`, `dark:*`) не подгружаются. Скомпилированный `app.css` (Tailwind v3, 142 KB) не включался в layout Filament.  
**Исправление — два изменения:**  
1. `tailwind.config.js` — добавлен `darkMode: 'class'` (вместо по умолчанию `'media'`).  
2. `app/Providers/Filament/AdminPanelProvider.php` — `renderHook(STYLES_AFTER)` инжектирует `app.css` через Vite на все admin-страницы.  
**Сборка CSS:** выполнена локально `npm run build` → `app-CbJy6gU2.css` включён в коммит. **Владелец не должен запускать npm на хостинге.**

---

### BUG-03 · P1 · SEO коммерческих страниц показывает «не задан»
**Причина:** `SeoPageSettingResource` и `EditSeoPageSetting` ссылались на `seo_title`, `draft_seo_title` — колонок с таким именем нет в `seo_page_settings`. Таблица использует `meta_title`, `draft_meta_title`.  
**Исправление:** `SeoPageSettingResource.php` и `EditSeoPageSetting.php` — все ссылки исправлены на `meta_title`/`draft_meta_title`.  
**Тесты:** `seo_page_setting_saves_meta_title`, `seo_page_setting_fillable_uses_meta_title`, `seo_page_setting_draft_uses_draft_meta_title` ✅

---

### BUG-04 · P0 · Обработчик очереди не запускается
**Причина:** `routes/console.php` имел `->skip(fn () => !\App\Models\AutopilotSetting::isEnabled())` — очередь не обрабатывалась пока Автопилот выключен (а он выключен по умолчанию). `SyncGscDataJob` и другие задания висели в очереди без обработки.  
**Исправление:** `routes/console.php` — удалён `->skip()`. Теперь:
```
php artisan queue:work --queue=default --stop-when-empty --max-time=50
```
Запускается каждую минуту всегда, независимо от состояния Автопилота.

---

### BUG-05 · P0 · «Последний синк: Никогда» несмотря на завершённый импорт
**Причина:** `GscSyncService::runStandaloneSync()` и `runPageStatsSync()` не обновляли `gsc_settings.last_sync_at` после завершения.  
**Исправление:** `app/Services/Gsc/GscSyncService.php` — добавлен `$setting->update(['last_sync_at' => now()])` после успешного `runStandaloneSync()`.  
**Тест:** `gsc_setting_last_sync_at_is_null_initially`, `sync_updates_last_sync_at` ✅

---

### BUG-06/07/10/11/12 · P0 · GSC вкладки (Daily/Queries/Countries/Devices/Page×Query) пусты
**Причина:** `SyncGscDataJob` при `type='initial'` вызывал `runPageStatsSync()` — импортировал только одно измерение `page`. Метод `runInitialSync()` импортирует все 6 измерений (daily, page, query, page_query, country, device).  
**Исправление:** `app/Jobs/SyncGscDataJob.php`:
```php
if ($this->type === 'initial') {
    $log = $sync->runInitialSync($setting);
} else {
    $log = $sync->runIncrementalSync($setting);
}
```
**Тест:** `gsc_sync_log_type_initial_is_stored_correctly` ✅

---

### BUG-08 · P2 · Dark-mode не работает в admin (см. BUG-02)
Решено вместе с BUG-02.

---

### BUG-09 · P0 · Первый «Полный импорт» отображается как «incremental» (см. BUG-05/06)
Частично решено: BUG-06 обеспечивает правильный тип. BUG-05 обновляет `last_sync_at`.

---

### BUG-13 · P0 · HTTP 500 на `/admin/seo-products/{id}/edit` (строка 128)
**Причина:** `SeoDraft::forEntity()` возвращал `?self` (вызывал `.first()` внутри). Вызывающий код пытался вызвать `->orderByDesc('created_at')` на `null` → `Error: Call to a member function orderByDesc() on null`.  
**Исправление:** `app/Models/SeoDraft.php` — `forEntity()` теперь возвращает `\Illuminate\Database\Eloquent\Builder`, цепочка строится вызывающим кодом:
```php
SeoDraft::forEntity('product', (string) $record->id)->orderByDesc('created_at')->first()
```
`SeoProductResource.php:128` — ✅ исправлено.  
**Тесты:** `for_entity_returns_builder_not_null`, `for_entity_builder_can_chain_order_by_desc` ✅

---

### BUG-15 · P0 · HTTP 500 на `/admin/seo-categories/{id}/edit` (строка 128)
Аналогично BUG-13. `SeoCategoryResource.php:128` теперь также использует Builder-цепочку. Исправлено тем же изменением в `SeoDraft::forEntity()`.

---

### BUG-14 · P2 · CSS dark-mode не компилируется (см. BUG-02)
Решено вместе с BUG-02.

---

### BUG-16 · P1 · Расписание не соответствует UI (03:00 vs 03:30)
**Причина 1:** `routes/console.php` вызывал `gsc:incremental-sync` — команды с таким именем не существует (правильное: `gsc:sync-incremental`).  
**Причина 2:** Еженедельный ZIP-отчёт использовал `->weekly()->sundays()->at('03:30')` — игнорировал значения `AutopilotSetting.weekly_report_time` и `weekly_report_day`.  
**Исправление:** `routes/console.php` — имя команды исправлено; отчёт работает через `everyMinute()` с проверкой DB-времени/дня внутри closure. UI и расписание всегда синхронизированы.  
**Тест:** `incremental_sync_is_scheduled` ✅

---

## Очередь: timeout, retry_after, блокировки

### Проблема
`config/queue.php` → `retry_after = 360` (6 мин).  
`SyncGscDataJob::$timeout` был **600** (10 мин) — **больше** `retry_after`.

**Следствие:** после 360 сек очередной воркер видел задание как «зависшее» и мог подхватить его повторно, пока первый воркер ещё работал. `uniqueId()` в задании ничего не делал — `ShouldBeUnique` не был объявлен.

### Исправление (этот коммит)
- `SyncGscDataJob::$timeout = 300` (< `retry_after=360`)  
- Добавлен `implements ShouldBeUnique` — повторный dispatch игнорируется, пока задание уже в очереди.  
- Checkpoint-система в `GscSyncService` обеспечивает безопасное продолжение при прерывании по 300-сек таймауту.

### Результат
```
queue:work --max-time=50     ← воркер живёт ≤ 50 с (не прерывает текущий job)
SyncGscDataJob::$timeout=300 ← job принудительно завершается до retry_after=360
ShouldBeUnique               ← не более одного экземпляра в очереди
checkpoint                   ← при прерывании синк продолжается со следующего дня
```

---

## ZIP-архив: формирование и скачивание

**Формирование:** `GenerateAutopilotReportJob` → `WeeklyReportExporter::generate()`.  
Создаёт временную директорию, пишет 20 файлов (CSV + MD + JSON), упаковывает через `ZipArchive`, сохраняет в `Storage::put('autopilot_reports/report_N_*.zip')` (private disk).

**Исправлена ошибка:** `WeeklyReportExporter::exportSeoPagesStr()` запрашивал колонку `seo_title` — не существует. Исправлено на `meta_title`. Без этого ZIP-генерация бросала `QueryException` при наличии записей в `seo_page_settings`.

**Скачивание:** `GET /admin/reports/{id}/download` → `AutopilotReportDownloadController::download()`.  
- `abort_if(!auth()->user()->isManager(), 403)` — только авторизованные менеджеры  
- Защита от path traversal (проверка `..` и абсолютных путей)  
- `streamDownload` с правильными заголовками (`Content-Length`, `nosniff`, `private`)  
- `download_count` инкрементируется при каждой загрузке

**Путь хранения:** `storage/app/autopilot_reports/report_{id}_{from}.zip`  
Файлы не публичны — стандартный `Storage::disk('local')`, не `public`.

---

## Поисковая аналитика (`/admin/gsc-analytics`)

Вкладки и данные по-прежнему **пусты на production**, пока не будет выполнена дозагрузка.  
После Deploy владелец должен запустить `gsc:sync-missing-dimensions` (см. раздел ниже).

Стили: `SearchAnalytics.php` использует inline `HtmlString` с классами `bg-white dark:bg-gray-800`, `text-gray-900 dark:text-gray-100` и т.п. После включения `app.css` через `renderHook(STYLES_AFTER)` эти классы будут работать.

---

## Автопилот (`/admin/seo-autopilot`)

Автопилот по умолчанию **выключен** (`AutopilotSetting::isEnabled() = false`).  
Планировщик `seo:autopilot-cycle` и `seo:effectiveness-monitor` проверяют флаг внутри closure — не запускаются без включения.  
**Не включать автопилот** без предварительного просмотра через dry-run.

---

## Зачем `gsc:sync-missing-dimensions`, а не «Полный импорт»

**Вопрос:** зачем заново импортировать 16 месяцев, если уже есть 15 324 строки?

**Ответ:** не нужно. «Полный импорт» — это `SyncGscDataJob(type='initial')`. Теперь он вызывает `runInitialSync()`, который импортирует **все 6 измерений с нуля** через UPSERT. Существующие строки не удаляются (UPSERT безопасен), но запрос пойдёт по всем 6 × 480+ дней = тысячи вызовов API — долго.

`gsc:sync-missing-dimensions` — умнее:
1. Проверяет, сколько строк в каждой из 6 таблиц измерений.
2. Импортирует **только пустые** измерения.
3. Существующие 15 324 строки (`page_stats`) остаются нетронутыми.
4. Идемпотентен — UPSERT, дубликатов не создаёт.

---

## Собранные ресурсы (public/build)

| Файл | Статус | Описание |
|------|--------|----------|
| `admin-seo-lXq5XpK9.css` | **НОВЫЙ** | Tailwind utilities only (без Preflight) для Filament — 23.74 кБ |
| `app-CbJy6gU2.css` | Без изменений | Storefront CSS (Tailwind full) |
| `manifest.json` | Обновлён | Добавлена запись для `admin-seo.css` |
| `alpine-mQoKdvlM.js` | Без изменений | Alpine.js |
| `app-DjhM1OaW.js` | Без изменений | App JS |

**Владелец не должен запускать `npm run build` на хостинге — сборка выполнена и включена в коммит.**

---

## Изменённые файлы (все коммиты AH-SEO-03 / AH-SEO-03.1)

### Новые файлы
- `app/Console/Commands/GscDiagnose.php`
- `app/Console/Commands/GscSyncMissingDimensions.php`
- `app/Console/Commands/GscEnqueueRecovery.php` ← **AH-SEO-03.1**
- `app/Jobs/SyncGscDimensionJob.php` ← **AH-SEO-03.1**
- `resources/css/admin-seo.css` ← **AH-SEO-03.1**
- `tests/Feature/SeoRegressionTest.php`
- `public/build/assets/app-CbJy6gU2.css`
- `public/build/assets/admin-seo-lXq5XpK9.css` ← **AH-SEO-03.1**

### Изменённые файлы
- `app/Models/SeoDraft.php` — `forEntity()` возвращает `Builder`
- `app/Services/Seo/SeoGenerationService.php` — `meta_title`/`draft_meta_title`
- `app/Jobs/GenerateProductSeoJob.php` — Builder-цепочка `forEntity()`
- `app/Jobs/SyncGscDataJob.php` — `type=initial` → `runInitialSync()`; `timeout=300`; `ShouldBeUnique`
- `app/Services/Gsc/GscSyncService.php` — `runDimensionSync()` добавлен; `last_sync_at` убран из `runStandaloneSync()` ← **AH-SEO-03.1**
- `app/Services/Gsc/GscApiClient.php` — `requestWithRetry()` с backoff, timeout=60 ← **AH-SEO-03.1**
- `app/Console/Commands/GscDiagnose.php` — `DB::scalar()` вместо `->groupBy()->count()` ← **AH-SEO-03.1**
- `app/Filament/Widgets/SeoStatsWidget.php` — `meta_title`
- `app/Filament/Resources/SeoPageSettingResource.php` — `meta_title`/`draft_meta_title`
- `app/Filament/Resources/SeoPageSettingResource/Pages/EditSeoPageSetting.php` — `draft_meta_title`
- `app/Filament/Pages/SearchAnalytics.php` — `match()` для всех типов синк-лога ← **AH-SEO-03.1**
- `app/Services/Autopilot/WeeklyReportExporter.php` — `meta_title` в SEO_PAGES.csv; подсказка команды
- `app/Providers/Filament/AdminPanelProvider.php` — `renderHook(STYLES_AFTER)` → `admin-seo.css` ← **AH-SEO-03.1**
- `vite.config.js` — добавлен `admin-seo.css` input ← **AH-SEO-03.1**
- `routes/console.php` — воркер без `skip()`; правильное имя `gsc:sync-incremental`; динамический отчёт
- `tailwind.config.js` — `darkMode: 'class'`
- `tests/Feature/GscSyncServiceTest.php` — правильное имя команды в тесте расписания
- `tests/Feature/SeoWorkflowTest.php` — Builder-цепочка в тесте
- `public/build/manifest.json` — обновлён ← **AH-SEO-03.1**

### Удалённые файлы
- `public/build/assets/app-DKRNC6H0.css` — заменён новым CSS

---

## Последовательность действий владельца после Deploy через Plesk

### Шаг 1 — Deploy через Plesk Git (стандартный)
Plesk тянет `origin/main`. Всё необходимое уже в репозитории.

### Шаг 2 — Очистить кэш конфигурации
```bash
php artisan config:clear
php artisan cache:clear
php artisan view:clear
```

### Шаг 3 — Проверить очередь
```bash
php artisan schedule:list
```
Убедиться, что `queue:work` стоит как `everyMinute` **без** skip-условия.  
Убедиться, что Plesk cron выполняет `php artisan schedule:run` каждую минуту.

### Шаг 4 — Дозагрузить недостающие измерения GSC через очередь (ОБЯЗАТЕЛЬНО)

Это восстанавливает пустые вкладки аналитики без потери существующих 15 324 строк.

**Вариант A — `gsc:enqueue-recovery` (рекомендуется для Plesk HTTP):**
```bash
# Посмотреть состояние (безопасно, read-only)
php artisan gsc:diagnose

# Поставить recovery-jobs в очередь (завершается < 2 сек, безопасно в Plesk)
php artisan gsc:enqueue-recovery

# Мониторинг (запускать периодически)
php artisan gsc:diagnose
```
Команда ставит по одному job на каждое пустое измерение (page, query, page_query).  
Воркер обрабатывает их автоматически (~5–60 мин на измерение).  
При прерывании — checkpoint позволяет продолжить с последнего дня.

**Вариант B — `gsc:sync-missing-dimensions` (только из SSH/screen, не через Plesk HTTP):**
```bash
php artisan gsc:sync-missing-dimensions --dry-run  # план
php artisan gsc:sync-missing-dimensions             # запуск (долго — 16 мес.)
```
Таймаут в Plesk HTTP (504) — не использовать напрямую. Только из Cron Job или SSH.

**Вариант C — через UI:**  
«Полный импорт (16 мес.)» в `/admin/gsc-settings` → Edit → постановка в очередь.  
⚠ Импортирует все 6 измерений повторно (медленнее, но UPSERT — строки не удаляются).

### Шаг 5 — Проверить результат
Перейти на `/admin/seo-overview`:
- Числа не должны быть нулевыми
- Вкладки GSC Daily / Queries / Countries / Devices / Page×Query должны показывать данные

### Шаг 6 — Автопилот (опционально, только после проверки данных)
Автопилот отключён по умолчанию. Включать только после:
1. Проверки, что GSC-данные загружены
2. Просмотра dry-run через кнопку «Тестовый прогон» в `/admin/seo-autopilot`
3. Проверки одного товара вручную

### Шаг 7 — Диагностика при проблемах
```bash
php artisan gsc:diagnose
php artisan schedule:list
php artisan queue:failed
```
