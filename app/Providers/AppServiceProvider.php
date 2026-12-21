<?php

namespace App\Providers;

use App\Models\AgentDsa\AgentDsa;
use App\Models\Campagne\CampagneOperation;
use App\Observers\CampagneOperationObserver;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        Model::preventSilentlyDiscardingAttributes(!app()->isProduction());
        Model::preventLazyLoading(!app()->isProduction());
        AgentDsa::observe(\App\Observers\AgentDsaObserver::class);
        CampagneOperation::observe(CampagneOperationObserver::class);
        Schema::defaultStringLength(191);

        Gate::define('viewApiDocs', function ($user = null) {
            return !app()->isProduction()
                || in_array(request()->ip(), config('security.docs_ips'), true);
        });

        // Les cookies sont réglés uniquement dans config/session.php.
        if (app()->isProduction()) {
            URL::forceScheme('https');
        }

        RateLimiter::for('api', fn (Request $r) => Limit::perMinute(60)->by($r->user()?->id ?: $r->ip()));

        RateLimiter::for('login', fn (Request $r) => [
            Limit::perMinute(5)->by('id:' . mb_strtolower(trim((string) $r->input('nom_utilisateur'))) . '|' . $r->ip()),
            Limit::perMinute(20)->by('ip:' . $r->ip()),
        ]);

        RateLimiter::for('2fa', fn (Request $r) => Limit::perMinute(6)->by($r->ip()));
        RateLimiter::for('refresh', fn (Request $r) => Limit::perMinute(10)->by($r->ip()));
        RateLimiter::for('password', fn (Request $r) => Limit::perMinute(3)->by($r->ip()));
        RateLimiter::for('sensitive', fn (Request $r) => Limit::perMinute(10)->by($r->user()?->id ?: $r->ip()));
        RateLimiter::for('expiration', fn () => Limit::perMinute(1)->by('check-expiring-lots-job'));
    }
}
