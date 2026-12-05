<?php

namespace App\Providers;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        date_default_timezone_set('Asia/Kuala_Lumpur');
        config(['app.timezone' => 'Asia/Kuala_Lumpur']);

        Schema::defaultStringLength(191);

        if (
            request()->isSecure()
            || request()->header('x-forwarded-proto') === 'https'
            || request()->server('HTTP_X_FORWARDED_PROTO') === 'https'
            || request()->header('X-Forwarded-Ssl') === 'on'
            || str_contains(request()->getHost(), 'site.je')
            || app()->environment('production')
        ) {
            URL::forceScheme('https');
        }

        if (config('database.default') === 'sqlite') {
            try {
                DB::statement('PRAGMA journal_mode = WAL;');
                DB::statement('PRAGMA synchronous = NORMAL;');
                DB::statement('PRAGMA temp_store = MEMORY;');
                DB::statement('PRAGMA mmap_size = 1073741824;');
                DB::statement('PRAGMA cache_size = -262144;');
            } catch (\Throwable $e) {
            }
        }
    }
}
