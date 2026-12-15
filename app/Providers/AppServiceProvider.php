<?php

namespace App\Providers;

use App\Models\Orders;
use App\Models\Products;
use App\Observers\ProductionAdminChangeObserver;
use App\Policies\LabelPolicy;
use Illuminate\Support\Facades\Gate;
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
        Orders::observe(ProductionAdminChangeObserver::class);
        Products::observe(ProductionAdminChangeObserver::class);
        Gate::define('viewProductionLabels', [LabelPolicy::class, 'viewProduction']);
        Gate::define('registerLabelPrintEvents', [LabelPolicy::class, 'registerPrintEvents']);
    }
}
