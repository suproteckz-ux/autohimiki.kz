# CHECKPOINT: AH-SEO-02 — Port and Adapt NetBazar SEO Module

**Date:** 2026-12-08  
**Branch:** main  
**Status:** COMPLETE — all deliverables implemented, tests written, final blockers resolved, ready for deploy

---

## AH-SEO-02 Final Blockers (resolved 2026-12-08)

### 1. Testing Environment
- Enabled `pdo_sqlite` and `sqlite3` in PHP 8.3 php.ini (DLLs were present but commented out)
- Created `database/migrations/2025_01_000_create_users_table.php` — users table migration with `hasTable` guard (SQLite test bootstrap was failing with "no such table: users")
- Added `<ini name="memory_limit" value="512M"/>` to `phpunit.xml` (Blade compilation exhausted 128MB default)

### 2. NB-SEO-09.7 Audit
All 14 mechanisms verified present in Autohimiki code. No code changes were needed except:
- **Admin role guard**: Added `isManager()` check to `AutopilotReportDownloadController::download()` — previously only checked `auth()->check()`, now also verifies `role in ('admin', 'manager')`

### 3. SEO Categories Resource
Created complete Filament resource with 3 files:
- `app/Filament/Resources/SeoCategoryResource.php` — full resource with meta_title, meta_description, h1, seo_text_top editing; AI draft section; SERP preview; revision history; table with seo_fill_status badges; bulk generate/publish actions
- `app/Filament/Resources/SeoCategoryResource/Pages/ListSeoCategories.php` — mass generation (missing/incomplete/all_active scopes), publish all drafts
- `app/Filament/Resources/SeoCategoryResource/Pages/EditSeoCategory.php` — generate, regenerate, publish (with blocking-warning confirmation), view public, rollback; `afterSave()` records manual revisions

### 4. Interface Contrast — All SEO Pages
Converted all hardcoded inline dark colors to Tailwind dark-mode classes:
- `app/Filament/Pages/SeoAutopilot.php` — KPI row, status bar, action buttons, changes table, monitoring table, reports controls, reports table; all empty-state paragraphs
- `app/Filament/Pages/SearchAnalytics.php` — entire `alpineTable()` component (search bar, filters, pagination, table, header, rows, badges); `syncStatusBadge()`, `entityEditHtml()`, empty-state spans
- `app/Filament/Resources/SeoProductResource.php` — draft status badges (published/draft/default)
- `app/Filament/Resources/SeoCategoryResource.php` — draft status badges (published/draft/default)

---

---

## Overview

This checkpoint documents the complete port and adaptation of the NetBazar SEO module
to Autohimiki.kz. The two modules are **fully independent** — no shared code, no shared
DB tables, no NetBazar credentials copied.

---

## Critical Constraints (all satisfied)

| Constraint | Status |
|---|---|
| NetBazar strictly read-only | ✅ No NetBazar files modified |
| No APP_KEY / secrets copied | ✅ |
| No production deploy triggered | ✅ |
| No existing SEO content modified on install | ✅ Migrations are additive only |
| Autopilot DISABLED after installation | ✅ `is_enabled=false` default |
| GSC key to be entered manually via admin | ✅ |
| Do NOT use NetBazar git remotes | ✅ |

---

## Architecture Adaptations (Autohimiki vs NetBazar)

| Aspect | NetBazar | Autohimiki |
|---|---|---|
| Entity ID | `products.sku` (string) | `products.id` (integer → string) |
| SEO storage | `product_seo_overrides` table | Directly in `products.meta_title` etc. |
| Product PK field | `sku` | `id` |
| Active flag | `present=1` | `is_active=1` |
| Product URL | `/product/{url_slug}` | `/product/{slug}` |
| Category table | `kaspi_categories` | `categories` |
| Category URL | `/catalog/{slug}` | `/catalog/{slug}` or `/catalog/{parent}/{child}` |
| GSC domain property | `sc-domain:netbazar.kz` | `sc-domain:autohimiki.kz` |
| GSC service account | Different | `netbazar-gsc@netbazar-seo.iam.gserviceaccount.com` |
| AI brand filter | 'netbazar' | 'autohimiki' |
| Autopilot join | `p.sku = ao.entity_id` | `CAST(p.id AS CHAR) = ao.entity_id` |

---

## Database Migrations (13 files)

| File | Description |
|---|---|
| `2026_12_07_000001_create_seo_revisions_table.php` | Full SEO change history with rollback |
| `2026_12_07_000002_create_seo_drafts_table.php` | AI draft content (entity_type/entity_id) |
| `2026_12_07_000003_create_seo_ai_settings_table.php` | OpenAI provider config, limits, prompts |
| `2026_12_07_000004_create_ai_usage_logs_table.php` | Per-request cost tracking |
| `2026_12_07_000005_create_seo_generation_batches_table.php` | Batch job tracking |
| `2026_12_07_000006_create_seo_page_settings_table.php` | Static page SEO (home, catalog, etc.) |
| `2026_12_07_000007_create_gsc_settings_table.php` | GSC connection + encrypted key |
| `2026_12_07_000008_create_gsc_analytics_tables.php` | gsc_daily_stats, gsc_page_stats, gsc_query_stats, gsc_page_query_stats, gsc_sync_logs |
| `2026_12_07_000009_add_unique_constraints_to_gsc_tables.php` | Upsert uniqueness guarantees |
| `2026_12_07_000010_create_autopilot_tables.php` | AutopilotSetting, Run, Opportunity, Optimization, Monitoring, Report |
| `2026_12_07_000011_create_autopilot_baseline_history_table.php` | Baseline archive for re-lock |
| `2026_12_07_000012_create_failed_jobs_table.php` | Queue failure table (guarded with hasTable) |
| `2025_01_000_create_users_table.php` | Users table bootstrap for SQLite tests (hasTable guard — no-op on MySQL) |

---

## Models (15 files)

`app/Models/`: SeoRevision, SeoDraft, SeoAiSetting, AiUsageLog, SeoGenerationBatch,
SeoPageSetting, GscSetting, GscSyncLog, AutopilotSetting, AutopilotRun,
AutopilotOpportunity, AutopilotOptimization, AutopilotMonitoring, AutopilotReport,
AutopilotBaselineHistory

---

## Services

### GSC Services
- `GscAuthService` — JWT + OAuth2 token exchange (raw OpenSSL, no SDK)
- `GscApiClient` — Search Analytics API wrapper
- `GscUrlResolver` — Maps `/product/{slug}` and `/catalog/{parent}/{child}` to entity IDs
- `GscSyncService` — Day-by-day import with checkpoint/resume; handles daily/page/query/page+query dimensions

### SEO AI Services
- `SeoAiProvider` (interface)
- `MockSeoAiProvider` — deterministic output for tests (no API calls)
- `OpenAiSeoProvider` — Chat Completions with JSON Schema Structured Outputs (strict=true, PROMPT_VERSION='3.0')
- `SeoGenerationService` — draft generation, publish, rollback; entity_id = `string(products.id)`

### Autopilot Services
- `AnalysisPeriodResolver` — resolves GSC date window from last available data
- `GscDataSuitabilityChecker` — validates sufficient GSC data before running autopilot
- `SeoChangeValidator` — brand protection ('autohimiki'), content quality checks
- `EffectivenessMonitor` — 7/14/28/56-day monitoring checkpoints
- `SeoOpportunityAnalyzer` — 4 scenarios: low_ctr, position_growth, keyword_gap, performance_drop
- `AutopilotAiOptimizer` — generates AI suggestions for opportunities
- `AutopilotPublisher` — publishes approved optimizations to products/categories tables
- `AutopilotOrchestrator` — orchestrates full cycle; lockBaseline on first enable
- `WeeklyReportExporter` — ZIP with 20 files (GSC CSVs, SEO CSVs, SUMMARY.md, MANIFEST.json)

### Exceptions
- `BudgetLimitException`
- `BatchCancelledException`

---

## Jobs (4 files)

- `GenerateProductSeoJob` — takes `int $productId`; dispatched per product
- `SyncGscDataJob` — wraps GscSyncService for 'incremental' | 'initial' type
- `RunAutopilotCycleJob` — dispatches full autopilot cycle
- `GenerateAutopilotReportJob` — generates weekly ZIP report

---

## Console Commands (6 files)

| Command | Description |
|---|---|
| `gsc:incremental-sync` | Daily incremental GSC sync |
| `gsc:sync-page-queries` | Historical page+query sync with checkpoint |
| `gsc:sync-page-stats` | Standalone page stats recovery |
| `gsc:sync-query-stats` | Standalone query stats recovery |
| `gsc:remap-page-entities` | Backfill entity_type/entity_id for null rows |
| `autopilot:prune-reports` | Remove ZIP reports older than N days |

---

## Filament Admin Pages (5 pages)

| Page | Nav Group | Sort |
|---|---|---|
| `SeoOverview` | SEO и продвижение | 1 |
| `SearchAnalytics` | SEO и продвижение | 3 |
| `GscSettings` | SEO и продвижение | 4 |
| `SeoAiSettings` | SEO и продвижение | 5 |
| `SeoAutopilot` | SEO и продвижение | 6 |

---

## Filament Resources (4 resources)

- `SeoProductResource` — direct SEO editing on products table (no seoOverride relation)
- `SeoCategoryResource` — full category SEO management with AI generation, drafts, publish, history, rollback
- `SeoGenerationBatchResource` — batch job monitoring
- `SeoPageSettingResource` — static page SEO management

---

## Filament Widgets (3 widgets)

- `GscStatsWidget` — clicks/impressions/CTR/position for selected period
- `GscClicksChartWidget` — chart of clicks over time
- `SeoStatsWidget` — products with/without SEO, draft counts

---

## Routes Added

**routes/web.php:**
```
GET /admin/reports/{id}/download  → AutopilotReportDownloadController@download
    name: admin.reports.download
    middleware: web, auth
```

**routes/console.php (scheduler):**
- `gsc:incremental-sync` — daily at 02:00 UTC
- `RunAutopilotCycleJob` — daily at 03:00 UTC (skipped if autopilot disabled)
- `GenerateAutopilotReportJob` — weekly Sundays 03:30 UTC (if weekly_report_enabled)
- `autopilot:prune-reports` — monthly at 04:00
- `EffectivenessMonitor::updateAll()` — daily at 04:00 UTC

---

## Tests (4 test files, 50+ test methods)

| File | Tests |
|---|---|
| `tests/Feature/SeoWorkflowTest.php` | Draft isolation, AI generation, publish workflow, rollback, cost limits, bulk dispatch |
| `tests/Feature/OpenAiSeoProviderTest.php` | JSON Schema structure, HTTP payload, error handling (400/429/refusal/length), result contract |
| `tests/Feature/GscSyncServiceTest.php` | GscSetting, GscAuthService, GscApiClient, GscSyncService, GscUrlResolver, pagination, day-by-day, checkpoint/resume, remapEntities, scheduler registration, widget #[On] attributes |
| `tests/Feature/SeoMetaTagsTest.php` | Product page meta tags, OG tags, JSON-LD, canonical, 404 for inactive/unknown, home page, SEO import isolation |

---

## Post-Installation Checklist (for owner)

1. Run migrations: `php artisan migrate`
2. Go to `/admin/seo-settings` → GSC Settings
3. Enter `sc-domain:autohimiki.kz` as GSC property
4. Upload service account JSON key (from Google Cloud Console)
5. Click "Проверить подключение"
6. Run initial GSC sync: "Полная синхронизация GSC"
7. Add OpenAI API key in SEO → AI Settings
8. Run test generation on one product
9. Review draft, publish if satisfied
10. Enable Autopilot only after reviewing dry-run results

**Autopilot is DISABLED by default. Do not enable without dry-run review.**

---

## Files NOT modified in Autohimiki (by design)

- Existing products table (additive columns only via SEO module — none needed, columns already existed)
- Existing categories table (additive columns only — `meta_title`, `meta_description`, `h1`, `seo_text_top` already in schema)
- No existing SEO content modified
- No existing routes removed or changed
- No existing controllers modified
