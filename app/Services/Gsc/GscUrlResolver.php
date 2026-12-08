<?php

namespace App\Services\Gsc;

use Illuminate\Support\Facades\DB;

/**
 * Maps a GSC page URL to a catalog entity (product, category, page).
 *
 * URL patterns handled (in priority order):
 *   /product/{slug}             → product (products.id by slug)
 *   /catalog/{slug}             → root category (categories.id by slug, parent_id IS NULL)
 *   /catalog/{parent}/{child}   → subcategory (categories.id by slug + parent slug join)
 *   Static pages                → page (via seo_page_settings.page_key)
 *   / (home)                    → page:home
 *   Other                       → entity_type:null (not actionable by autopilot)
 *
 * Per-lookup errors are non-fatal: a bad URL returns null entity rather than aborting sync.
 */
class GscUrlResolver
{
    public function resolve(string $url): array
    {
        $path = parse_url($url, PHP_URL_PATH) ?? $url;
        $path = rtrim($path, '/');

        if ($path === '' || $path === '/') {
            return ['entity_type' => 'page', 'entity_id' => 'home'];
        }

        // /product/{slug} → products.id
        if (preg_match('#^/product/(.+)$#', $path, $m)) {
            try {
                $id = DB::table('products')->where('slug', $m[1])->value('id');
                if ($id) return ['entity_type' => 'product', 'entity_id' => (string) $id];
            } catch (\Throwable) {}
        }

        // /catalog/{parent}/{child} → subcategory (two-segment)
        if (preg_match('#^/catalog/([^/]+)/([^/]+)$#', $path, $m)) {
            try {
                $id = DB::table('categories as c')
                    ->join('categories as p', 'p.id', '=', 'c.parent_id')
                    ->where('c.slug', $m[2])
                    ->where('p.slug', $m[1])
                    ->value('c.id');
                if ($id) return ['entity_type' => 'category', 'entity_id' => (string) $id];
            } catch (\Throwable) {}
        }

        // /catalog/{slug} → root category (single-segment)
        if (preg_match('#^/catalog/([^/]+)$#', $path, $m)) {
            try {
                $id = DB::table('categories')
                    ->where('slug', $m[1])
                    ->whereNull('parent_id')
                    ->value('id');
                if ($id) return ['entity_type' => 'category', 'entity_id' => (string) $id];
            } catch (\Throwable) {}
        }

        // Static pages (catalog index, about, contacts, etc.)
        try {
            $stripped = ltrim($path, '/');
            $pageKey  = DB::table('seo_page_settings')->where('page_key', $stripped)->value('page_key');
            if ($pageKey) return ['entity_type' => 'page', 'entity_id' => $pageKey];
        } catch (\Throwable) {}

        return ['entity_type' => null, 'entity_id' => null];
    }
}
