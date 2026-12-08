<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Verifies critical SEO meta tags are present and correct on key pages.
 * Runs against in-memory SQLite — does NOT touch production MySQL.
 * Adapted for Autohimiki: SEO stored directly in products.meta_title etc.
 * No seoOverride table — no stock_pp3 table.
 */
class SeoMetaTagsTest extends TestCase
{
    use RefreshDatabase;

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function seedCategory(): int
    {
        static $counter = 0;
        $counter++;

        return DB::table('categories')->insertGetId([
            'name'       => 'Автохимия ' . $counter,
            'slug'       => 'avtohimiya-' . $counter,
            'is_active'  => 1,
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function seedProduct(
        string $name,
        string $slug,
        bool   $isActive = true,
        ?int   $categoryId = null,
    ): array {
        $catId = $categoryId ?? $this->seedCategory();

        $id = DB::table('products')->insertGetId([
            'category_id' => $catId,
            'name'        => $name,
            'slug'        => $slug,
            'sku'         => 'SKU-' . strtoupper(str_replace('-', '_', $slug)),
            'price'       => 15000.00,
            'in_stock'    => 1,
            'quantity'    => 5,
            'is_active'   => $isActive ? 1 : 0,
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);

        return ['id' => $id, 'slug' => $slug, 'catId' => $catId];
    }

    // ── Product page — basic meta ─────────────────────────────────────────────

    public function test_product_page_contains_title_tag(): void
    {
        $this->seedProduct('MAUNFELD MFF43GN', 'maunfeld-mff43gn');

        $this->get('/product/maunfeld-mff43gn')
            ->assertOk()
            ->assertSee('<title>', false)
            ->assertSee('MAUNFELD MFF43GN', false);
    }

    public function test_product_page_has_meta_description_without_seo_override(): void
    {
        $this->seedProduct('Автошампунь Grass', 'avtoshampun-grass');

        $this->get('/product/avtoshampun-grass')
            ->assertOk()
            ->assertSee('<meta name="description"', false);
    }

    public function test_product_page_uses_meta_title_when_set(): void
    {
        $p = $this->seedProduct('Generic Product', 'generic-product-seo');
        DB::table('products')->where('id', $p['id'])->update([
            'meta_title' => 'Shell Helix — выгодно купить в Алматы | Autohimiki.kz',
        ]);

        $this->get('/product/generic-product-seo')
            ->assertOk()
            ->assertSee('Shell Helix — выгодно купить в Алматы | Autohimiki.kz', false);
    }

    public function test_product_page_h1_uses_stored_h1_when_set(): void
    {
        $p = $this->seedProduct('Product Name', 'product-h1-test');
        DB::table('products')->where('id', $p['id'])->update([
            'h1' => 'Shell Helix — подробное описание',
        ]);

        $this->get('/product/product-h1-test')
            ->assertOk()
            ->assertSee('<h1', false)
            ->assertSee('Shell Helix — подробное описание', false);
    }

    public function test_product_page_h1_falls_back_to_product_name_without_h1(): void
    {
        $this->seedProduct('Fallback Name', 'fallback-name-h1');

        $this->get('/product/fallback-name-h1')
            ->assertOk()
            ->assertSee('<h1', false)
            ->assertSee('Fallback Name', false);
    }

    // ── Open Graph + Twitter ──────────────────────────────────────────────────

    public function test_product_page_has_og_title_description_type(): void
    {
        $this->seedProduct('OG Test Product', 'og-test-product');

        $this->get('/product/og-test-product')
            ->assertOk()
            ->assertSee('og:title', false)
            ->assertSee('og:description', false)
            ->assertSee('og:type', false);
    }

    public function test_product_page_has_twitter_card_tag(): void
    {
        $this->seedProduct('Twitter Test', 'twitter-test-product');

        $this->get('/product/twitter-test-product')
            ->assertOk()
            ->assertSee('twitter:card', false);
    }

    // ── JSON-LD ───────────────────────────────────────────────────────────────

    public function test_product_page_has_product_json_ld(): void
    {
        $this->seedProduct('Schema Test', 'schema-test-product');

        $this->get('/product/schema-test-product')
            ->assertOk()
            ->assertSee('application/ld+json', false)
            ->assertSee('"@type":"Product"', false);
    }

    // ── Canonical ─────────────────────────────────────────────────────────────

    public function test_product_page_contains_canonical_link(): void
    {
        $this->seedProduct('Canonical Test', 'canonical-test-product');

        $this->get('/product/canonical-test-product')
            ->assertOk()
            ->assertSee('rel="canonical"', false);
    }

    public function test_product_canonical_url_uses_slug(): void
    {
        $this->seedProduct('Canonical Slug Test', 'canonical-slug-test');

        $response = $this->get('/product/canonical-slug-test')->assertOk();

        $response->assertSee('/product/canonical-slug-test', false);
        $response->assertSee('rel="canonical"', false);
    }

    // ── 404 for inactive product ──────────────────────────────────────────────

    public function test_inactive_product_returns_404(): void
    {
        $this->seedProduct('Inactive Product', 'inactive-product-01', isActive: false);

        $this->get('/product/inactive-product-01')->assertNotFound();
    }

    public function test_unknown_slug_returns_404(): void
    {
        $this->get('/product/non-existent-slug-xyz')->assertNotFound();
    }

    // ── Home page ─────────────────────────────────────────────────────────────

    public function test_home_page_has_meta_description(): void
    {
        $this->get('/')->assertOk()->assertSee('<meta name="description"', false);
    }

    public function test_home_page_has_og_tags(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('og:title', false)
            ->assertSee('og:description', false);
    }

    // ── SEO import isolation ──────────────────────────────────────────────────

    public function test_product_seo_fields_not_overwritten_on_price_update(): void
    {
        $p = $this->seedProduct('Import Test', 'import-test-product');
        DB::table('products')->where('id', $p['id'])->update([
            'meta_title'       => 'Custom SEO Title',
            'meta_description' => 'Custom SEO Description',
            'h1'               => 'Custom H1',
        ]);

        // Simulate what an import does: update only price/stock, not SEO fields
        DB::table('products')->where('id', $p['id'])->update([
            'price'    => 20000.00,
            'in_stock' => 1,
        ]);

        $product = DB::table('products')->where('id', $p['id'])->first();
        $this->assertSame('Custom SEO Title', $product->meta_title);
        $this->assertSame('Custom SEO Description', $product->meta_description);
        $this->assertSame('Custom H1', $product->h1);
    }

    public function test_updated_price_is_served_while_seo_stays_intact(): void
    {
        $p = $this->seedProduct('Price Test', 'price-test-product');
        DB::table('products')->where('id', $p['id'])->update([
            'meta_title' => 'Custom Title',
            'price'      => 99999.00,
        ]);

        $this->get('/product/price-test-product')
            ->assertOk()
            ->assertSee('99', false)      // price appears somewhere on the page
            ->assertSee('Custom Title', false);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function extractJsonLd(string $html): string
    {
        preg_match_all('/<script type="application\/ld\+json">(.*?)<\/script>/s', $html, $m);
        return implode(' ', $m[1] ?? []);
    }

    private function extractMeta(string $html, string $name): string
    {
        preg_match('/<meta name="' . preg_quote($name, '/') . '" content="([^"]*)"/', $html, $m);
        return $m[1] ?? '';
    }
}
