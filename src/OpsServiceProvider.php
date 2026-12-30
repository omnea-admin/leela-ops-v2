<?php

namespace Leela\Ops;

use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Leela\Ops\Auth\Http\RequireOpsAccess;
use Leela\Ops\Auth\IlluminateTransport;
use Leela\Ops\Auth\OmneaSsoClient;
use Leela\Ops\Auth\OpsAuthenticator;
use Leela\Ops\Blessings\BlessingBatchService;
use Leela\Ops\Blessings\BlessingService;
use Leela\Ops\Blessings\Console\BlessingsCommand;
use Leela\Ops\Blessings\OmneaIdentity;
use Leela\Ops\Costing\CostSheetService;

/** Registers the Leela Ops migrations (this package owns every migration of the shared Leela database) and the Omnea sign-in. */
class OpsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/leela-ops.php', 'leela-ops');
        $this->app->singleton(OmneaSsoClient::class, fn ($app) => new OmneaSsoClient($app['config']->get('leela-ops.sso'), new IlluminateTransport));
        $this->app->singleton(OpsAuthenticator::class, function ($app) {
            $cache = $app->make(Cache::class);

            return new OpsAuthenticator(
                $app->make(OmneaSsoClient::class),
                (int) $app['config']->get('leela-ops.sso.userinfo_cache_seconds', 60),
                fn (string $key, int $ttl, \Closure $load) => $cache->remember($key, $ttl, $load),
            );
        });
        $this->app->bind(CostSheetService::class, fn ($app) => new CostSheetService($app['db']->connection(), $app['config']->get('leela-ops.costing', [])));
        $this->app->bind(BlessingService::class, fn ($app) => new BlessingService($app['db']->connection()));
        $this->app->bind(BlessingBatchService::class, fn ($app) => new BlessingBatchService($app['db']->connection()));
        $this->app->bind(OmneaIdentity::class, fn ($app) => new OmneaIdentity($app->make(Http::class), $app['config']->get('leela-ops.sso.issuer')));
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->publishes([__DIR__.'/../config/leela-ops.php' => config_path('leela-ops.php')], 'leela-ops-config');
        $this->app->make(Router::class)->aliasMiddleware('ops.auth', RequireOpsAccess::class);
        if ($this->app['config']->get('leela-ops.routes.enabled', true)) {
            Route::prefix($this->app['config']->get('leela-ops.routes.prefix', 'ops'))
                ->middleware($this->app['config']->get('leela-ops.routes.middleware', ['web']))
                ->group(__DIR__.'/../routes/ops.php');
        }
        if ($this->app['config']->get('leela-ops.blessings.enabled', false)) {
            Route::prefix($this->app['config']->get('leela-ops.blessings.prefix', 'api/blessings'))
                ->middleware($this->app['config']->get('leela-ops.blessings.middleware', ['api']))
                ->group(__DIR__.'/../routes/blessings.php');
        }
        if ($this->app->runningInConsole()) {
            $this->commands([BlessingsCommand::class]);
        }
    }
}
