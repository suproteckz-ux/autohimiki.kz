<?php

namespace App\Providers;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Observers\BrandObserver;
use App\Observers\CategoryObserver;
use App\Observers\ProductObserver;
use App\Services\Seo\OpenAiSeoProvider;
use App\Services\Seo\SeoAiProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(SeoAiProvider::class, OpenAiSeoProvider::class);
    }

    public function boot(): void
    {
        // ── Observers ─────────────────────────────────────────────
        RateLimiter::for('kaspi-import', fn (Request $request) => Limit::perMinute(6)->by($request->ip()));

        RateLimiter::for('kaspi-candidates', fn (Request $request) => Limit::perMinute(60)->by($request->ip()));

        RateLimiter::for('search', function (Request $request) {
            return Limit::perMinute(30)->by(
                optional($request->user())->id ?: $request->ip()
            );
        });

        RateLimiter::for('leads', function (Request $request) {
            return Limit::perMinutes(10, 5)->by(
                optional($request->user())->id ?: $request->ip()
            );
        });

        Product::observe(ProductObserver::class);
        Category::observe(CategoryObserver::class);
        Brand::observe(BrandObserver::class);

        // ── Пагинация через Tailwind CSS ──────────────────────────
        Paginator::useTailwind();
    }
}
