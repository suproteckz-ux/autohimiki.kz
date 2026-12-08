# CHECKPOINT — AH-SEO-03: Production Bug Fixes
**Date:** 2026-12-08  
**Branch:** main  
**Status:** ✅ ALL P0 BUGS FIXED — Ready for deploy + post-deploy sync

---

## Bug Fix Status

| Bug | Priority | Description | Status |
|-----|----------|-------------|--------|
| BUG-13 / BUG-15 | P0 | HTTP 500 on `/admin/seo-products/{id}/edit` and `/admin/seo-categories/{id}/edit` — `orderByDesc() on null` | ✅ FIXED |
| BUG-01 | P0 | `/admin/seo-overview` shows zeros for all metrics | ✅ FIXED |
| BUG-06/07/10/11/12 | P0 | GSC Analytics tabs (Daily/Queries/Countries/Devices/Page×Query) all empty | ✅ FIXED |
| BUG-05 / BUG-09 | P0 | "Последний синк: Никогда" despite successful import; first full import labeled "incremental" | ✅ FIXED |
| BUG-04 | P0 | Queue worker never processed jobs automatically | ✅ FIXED |
| BUG-03 | P1 | Commercial pages (Главная, Каталог, etc.) show Meta Title/Description as "не задан" | ✅ FIXED |
| BUG-16 | P1 | Weekly report UI shows 03:00 but schedule runs at 03:30 | ✅ FIXED |
| BUG-02 / BUG-08 / BUG-14 | P2 | Tailwind dark-mode utility classes missing in admin panel custom HTML | ✅ FIXED (requires `npm run build` after deploy) |

---

## Root Causes & Fixes

### BUG-13/BUG-15 — HTTP 500 on edit pages
**Root cause:** `SeoDraft::forEntity()` returned `?self` (called `.first()` internally), so chaining `.orderByDesc()` on `null` crashed.  
**Fix:** `app/Models/SeoDraft.php` — `forEntity()` now returns `\Illuminate\Database\Eloquent\Builder`, allowing callers to chain freely.

### BUG-01 — SEO Overview zeros
**Root cause:** `SeoStatsWidget` queried `seo_page_settings.seo_title` which doesn't exist (column is `meta_title`), threw `QueryException`, `catch(\Throwable)` silently reset all counters to 0.  
**Fix:** `app/Filament/Widgets/SeoStatsWidget.php` — `whereNotNull('meta_title')`.

### BUG-06/07/10/11/12 — GSC Analytics tabs empty
**Root cause:** `SyncGscDataJob` with `type='initial'` called `runPageStatsSync()` (page dimension only) instead of `runInitialSync()` (all 6 dimensions).  
**Fix:** `app/Jobs/SyncGscDataJob.php` — `type='initial'` now calls `runInitialSync($setting)`.

### BUG-05/BUG-09 — "Никогда" last sync timestamp
**Root cause 1:** `GscSyncService::runStandaloneSync()` never updated `gsc_settings.last_sync_at`.  
**Fix:** `app/Services/Gsc/GscSyncService.php` — added `$setting->update(['last_sync_at' => now()])` after sync completes.  
**Root cause 2:** First "Full Import" is dispatched as `type='initial'` but was treated as `'incremental'` (see BUG-06 fix).

### BUG-04 — Queue worker never ran
**Root cause:** `routes/console.php` queue worker schedule had `->skip(fn () => !\App\Models\AutopilotSetting::isEnabled())` — blocked when autopilot is off.  
**Fix:** `routes/console.php` — removed `->skip()`, queue worker now always runs every minute.

### BUG-03 — Commercial pages show "не задан"
**Root cause:** `SeoPageSettingResource` used column names `seo_title`/`seo_description`/`draft_seo_title` which don't exist (table uses `meta_title`/`draft_meta_title`).  
**Fix:** `app/Filament/Resources/SeoPageSettingResource.php` and `EditSeoPageSetting.php` — corrected all column references.

### BUG-16 — Schedule mismatch
**Root cause 1:** `routes/console.php` scheduled `gsc:incremental-sync` but artisan command is `gsc:sync-incremental`.  
**Root cause 2:** Weekly report used hardcoded `->weekly()->sundays()->at('03:30')` ignoring `AutopilotSetting.weekly_report_time`.  
**Fix:** `routes/console.php` — corrected command name; weekly report now uses `everyMinute()` with internal DB time/day check.

### BUG-02/08/14 — Dark-mode utility classes
**Root cause:** Filament v4's compiled CSS contains only `fi-*` semantic component classes. Standard Tailwind utility classes (used in custom `HtmlString` renders) were absent from any CSS file loaded on admin pages. `tailwind.config.js` also lacked `darkMode: 'class'`.  
**Fix:**  
- `tailwind.config.js` — added `darkMode: 'class'`  
- `app/Providers/Filament/AdminPanelProvider.php` — `renderHook(STYLES_AFTER)` loads `app.css` (Vite-versioned) on admin pages  
- **Requires `npm run build` on the production server after deploy to regenerate CSS with class-based dark mode**

---

## Files Changed

### New files
- `app/Console/Commands/GscDiagnose.php` — Read-only diagnostic command (`gsc:diagnose`)
- `app/Console/Commands/GscSyncMissingDimensions.php` — Repair command for missing dimensions (`gsc:sync-missing-dimensions`)
- `tests/Feature/SeoRegressionTest.php` — 15 regression tests covering all fixed bugs

### Modified files
- `app/Models/SeoDraft.php` — `forEntity()` returns `Builder`
- `app/Services/Seo/SeoGenerationService.php` — fixed `forEntity()` chaining; `draft_meta_title`/`meta_title` column names
- `app/Jobs/GenerateProductSeoJob.php` — fixed `forEntity()` chaining
- `app/Jobs/SyncGscDataJob.php` — `type='initial'` → `runInitialSync()`
- `app/Services/Gsc/GscSyncService.php` — `last_sync_at` updated after standalone sync
- `app/Filament/Widgets/SeoStatsWidget.php` — `meta_title` column fix
- `app/Filament/Resources/SeoPageSettingResource.php` — `meta_title`/`draft_meta_title` column fix
- `app/Filament/Resources/SeoPageSettingResource/Pages/EditSeoPageSetting.php` — `draft_meta_title` fix
- `routes/console.php` — queue worker unconditional; GSC command name; dynamic weekly report
- `tailwind.config.js` — `darkMode: 'class'`
- `app/Providers/Filament/AdminPanelProvider.php` — `renderHook(STYLES_AFTER)` for app.css
- `tests/Feature/GscSyncServiceTest.php` — updated scheduler test for `gsc:sync-incremental`
- `tests/Feature/SeoWorkflowTest.php` — fixed `forEntity()` chaining in test

---

## Test Results

```
Tests\Feature\SeoRegressionTest     15 passed   (all bugs covered)
Tests\Feature\SeoWorkflowTest       11 passed
Tests\Feature\GscSyncServiceTest    all passed  (scheduler test corrected)
```

**Pre-existing test failures (NOT caused by this PR, NOT regressions):**
- `KaspiForceRefreshApiTest` — missing GD PHP extension (`imagecreatetruecolor`)
- `KaspiGalleryRegressionTest` — same GD issue
- `OzonExportTest::taxonomy_mirror_not_present` — pre-existing
- `PublicPagesSmokeTest` — `gsc_settings` table missing in that test's manual DB setup (added in AH-SEO-02, never updated there)

---

## Post-Deploy Action Steps (OWNER)

### Step 1 — Trigger full GSC re-import (REQUIRED to populate empty analytics tabs)
The initial sync imported only `page_stats`. All other dimensions (daily, queries, countries, devices, page×query) are empty. After deploy:

1. Go to `/admin/gsc-settings` → Edit the active GSC setting
2. Click **"Полный импорт (16 мес.)"**
3. Wait for the queue worker to process the job (~5–15 min on shared hosting)
4. Verify at `/admin/seo-overview` → GSC tabs show data

**OR** run via SSH (if available):
```bash
php artisan gsc:sync-missing-dimensions
php artisan gsc:diagnose
```

### Step 2 — Rebuild CSS (REQUIRED for dark-mode admin fix)
After deploy, on the server or locally before deploy:
```bash
npm install
npm run build
```
This regenerates `public/build/assets/app-*.css` with `darkMode: 'class'`.  
Without this, admin panel utility classes work (light mode) but dark mode won't trigger.

### Step 3 — Verify queue worker
Run `php artisan schedule:list` and confirm:
- `queue:work` appears as `everyMinute` (no skip condition)
- `gsc:sync-incremental` appears as `dailyAt 02:00`
- `seo:weekly-report` appears as `everyMinute`

If the Plesk cron is set to run `php artisan schedule:run` every minute, the queue worker will process jobs automatically.

### Step 4 — Verify autopilot is NOT enabled
Before the first real launch, verify `/admin/seo-autopilot` has autopilot **disabled** (green toggle should be OFF). Enable only after reviewing dry-run results.

---

## Diagnostic Commands (safe, read-only)

```bash
# Check GSC data state across all 6 dimensions
php artisan gsc:diagnose

# Check which dimensions are empty and what needs to be imported
php artisan gsc:sync-missing-dimensions --dry-run

# Import only missing dimensions (page, query, page_query)
php artisan gsc:sync-missing-dimensions

# Check scheduler configuration
php artisan schedule:list
```
