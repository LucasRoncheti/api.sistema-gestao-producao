<?php

namespace App\Providers;

use App\Models\Orders;
use App\Models\Products;
use App\Models\StockStageList;
use App\Models\User;
use App\Observers\ProductionAdminChangeObserver;
use App\Policies\LabelPolicy;
use App\Policies\StockPolicy;
use App\Services\Orders\ProductionDeliveryDeadline;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(ProductionDeliveryDeadline::class);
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
        Gate::define('viewStock', [StockPolicy::class, 'view']);
        Gate::define('manageStock', [StockPolicy::class, 'manage']);
        Gate::define('configureStock', [StockPolicy::class, 'configure']);
        Gate::define('viewStageStockLists', [StockPolicy::class, 'viewStageLists']);
        Gate::define('adjustStockFromStageList', fn (User $user, StockStageList $list) => (new StockPolicy)->adjustStageList($user, $list));

        RateLimiter::for('stock-mutations', fn (Request $request) => Limit::perMinute(30)->by(($request->user()?->id ?? 'guest').'|'.$request->ip())
        );
    }
}
