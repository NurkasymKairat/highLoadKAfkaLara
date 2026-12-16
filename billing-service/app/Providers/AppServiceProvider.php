<?php

namespace App\Providers;

use App\Kafka\Producer;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Producer::class);
    }

    public function boot(): void
    {
    }
}
