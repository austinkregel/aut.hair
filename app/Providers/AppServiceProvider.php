<?php

namespace App\Providers;

use App\Models\OAuthClient;
use App\Repositories\KeyRepository;
use App\Repositories\KeyRepositoryContract;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        Passport::ignoreRoutes();
        // Passport 12 turns the password grant off by default; Passport 11 had it on,
        // and aut.hair still issues tokens through it.
        Passport::enablePasswordGrant();
        Passport::useClientModel(OAuthClient::class);
        $this->app->bind(KeyRepositoryContract::class, KeyRepository::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
