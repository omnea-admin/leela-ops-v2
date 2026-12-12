<?php

namespace Leela\Ops;

use Illuminate\Support\ServiceProvider;

/** Registers the Leela Ops migrations. This package owns every migration of the shared Leela database. */
class OpsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }
}
