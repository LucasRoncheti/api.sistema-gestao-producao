<?php

use App\Http\Controllers\Api\V1\CollaboratorController;
use App\Http\Controllers\Api\V1\CollaboratorFunctionController;
use App\Http\Controllers\Api\V1\CollaboratorSessionController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\ElectronPrintQueueController;
use App\Http\Controllers\Api\V1\FactoryPanelController;
use App\Http\Controllers\Api\V1\LabelController;
use App\Http\Controllers\Api\V1\LocalCustomerOrderController;
use App\Http\Controllers\Api\V1\LogsController;
use App\Http\Controllers\Api\V1\ManualController;
use App\Http\Controllers\Api\V1\OperatorActivityController;
use App\Http\Controllers\Api\V1\OperatorAdminNotificationController;
use App\Http\Controllers\Api\V1\OrdersController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\ProductionAnalysisController;
use App\Http\Controllers\Api\V1\ProductionChangeAlertController;
use App\Http\Controllers\Api\V1\ProductionDashboardController;
use App\Http\Controllers\Api\V1\ProductionDeadlineController;
use App\Http\Controllers\Api\V1\ProductionOrderAlertController;
use App\Http\Controllers\Api\V1\ProductSupplyCompositionController;
use App\Http\Controllers\Api\V1\ProdutosVhsysController;
use App\Http\Controllers\Api\V1\StageChecklistItemController;
use App\Http\Controllers\Api\V1\StageChecklistSubmissionController;
use App\Http\Controllers\Api\V1\StageController;
use App\Http\Controllers\Api\V1\StageQueueController;
use App\Http\Controllers\Api\V1\StageQueueParallelStageController;
use App\Http\Controllers\Api\V1\StageQueueStageController;
use App\Http\Controllers\Api\V1\StockController;
use App\Http\Controllers\Api\V1\StockOrderController;
use App\Http\Controllers\Api\V1\StockStageListController;
use App\Http\Controllers\Api\V1\SupplyEntryController;
use App\Http\Controllers\Api\V1\SupplyManufacturingController;
use App\Http\Controllers\Api\V1\SupportWidgetController;
use App\Http\Controllers\Api\V1\UsersController;
use App\Http\Controllers\Api\V1\UserStageController;
use App\Http\Controllers\Api\V1\VariationController;
use App\Http\Controllers\AuthController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::group([], function () {

    /*
    |--------------------------------------------------------------------------
    | PÚBLICAS (sem auth)
    |--------------------------------------------------------------------------
    */
    Route::post('/login', [AuthController::class, 'login']);
    Route::post('/operator-pin-login', [AuthController::class, 'operatorPinLogin']);
    Route::get('/support-users', [SupportWidgetController::class, 'users']);

    Route::get('/electron/print-queue/labels', [ElectronPrintQueueController::class, 'labels']);
    Route::post('/electron/print-queue/labels/{itemId}/mark-printed', [ElectronPrintQueueController::class, 'markPrinted']);
    Route::post('/electron/print-queue/labels/{itemId}/reprint', [ElectronPrintQueueController::class, 'reprint']);
    Route::get('/electron/labels/history', [ElectronPrintQueueController::class, 'history']);
    Route::post('/electron/labels/history/{itemId}/mark-printed', [ElectronPrintQueueController::class, 'markPrinted'])->defaults('fromHistory', true);
    Route::post('/electron/labels/history/{itemId}/reprint', [ElectronPrintQueueController::class, 'reprint'])->defaults('fromHistory', true);

    // Orders
    Route::get('/orders', [OrdersController::class, 'index']);

    // production
    // Stages
    Route::apiResource('stages', StageController::class);

    // products
    Route::patch('/products/{productId}/update-stage-queue', [ProductController::class, 'updateProductStageQueue']);
    Route::get('/products/{productId}/queue-sequence', [ProductController::class, 'queueSequence']);
    Route::put('/products/{productId}/queue-sequence', [ProductController::class, 'updateQueueSequence']);

    // Queues
    Route::apiResource('stage-queues', StageQueueController::class)->except(['destroy']);

    // Stages dentro da fila
    Route::get('stage-queues/{stageQueue}/stages', [StageQueueStageController::class, 'index']);
    Route::post('stage-queues/{stageQueue}/stages', [StageQueueStageController::class, 'store']);
    Route::put('stage-queues/{stageQueue}/stages/reorder', [StageQueueStageController::class, 'reorder']);
    Route::delete('stage-queues/{stageQueue}/stages/{stageId}', [StageQueueStageController::class, 'destroy']);
    Route::get('stage-queues/{stageQueue}/parallel-stages', [StageQueueParallelStageController::class, 'index']);
    Route::put('stage-queues/{stageQueue}/parallel-stages', [StageQueueParallelStageController::class, 'store']);

    // Stages do usuário
    Route::get('users/{user}/stages', [UserStageController::class, 'index']);
    Route::post('users/{user}/stages', [UserStageController::class, 'store']);
    Route::delete('users/{user}/stages/{stageId}', [UserStageController::class, 'destroy']);

    /*

    |--------------------------------------------------------------------------
    | PROTEGIDAS (auth:sanctum)
    |--------------------------------------------------------------------------
    */
    Route::middleware('auth:sanctum')->group(function () {

        // Acessível a QUALQUER usuário logado

        Route::post('/logout', [AuthController::class, 'logout']);
        Route::post('/logout-all', [AuthController::class, 'logoutAll']);
        Route::get('/me', [AuthController::class, 'me']);
        Route::get('/support-widget/identity', [SupportWidgetController::class, 'identity']);

        Route::prefix('manual')->group(function () {
            Route::get('/administracao', ManualController::class)
                ->defaults('area', 'administracao')->middleware('role:admin');
            Route::get('/operacao', ManualController::class)
                ->defaults('area', 'operacao')->middleware('role:operator');
            Route::get('/painel', ManualController::class)
                ->defaults('area', 'painel')->middleware('role:admin,painel');
        });

        Route::middleware('role:admin,operator')->prefix('stock')->group(function () {
            Route::get('/access', [StockController::class, 'access']);
            Route::get('/dashboard', [StockController::class, 'dashboard'])->middleware('can:viewStock');
            Route::get('/items', [StockController::class, 'items'])->middleware('can:viewStock');
            Route::get('/supply-categories', [StockController::class, 'categories'])->middleware('can:viewStock');
            Route::get('/supply-subcategories', [StockController::class, 'subcategories'])->middleware('can:viewStock');
            Route::get('/supplies', [StockController::class, 'supplies'])->middleware('can:viewStock');
            Route::get('/supplies/{supply}/variations', [VariationController::class, 'supplyIndex'])->middleware('can:viewStock');
            Route::post('/supplies/{supply}/variations', [VariationController::class, 'supplyStore'])->middleware(['stock.manage', 'collaborator.session', 'throttle:stock-mutations']);
            Route::post('/supplies/{supply}/variations/{variation}', [VariationController::class, 'supplyUpdate'])->middleware(['stock.manage', 'collaborator.session', 'throttle:stock-mutations']);
            Route::get('/movements', [StockController::class, 'movements'])->middleware('can:viewStock');
            Route::get('/favorites', [StockController::class, 'favorites'])->middleware('can:viewStock');
            Route::post('/favorites/toggle', [StockController::class, 'toggleFavorite'])->middleware('can:viewStock');
            Route::get('/supplies/{supply}/composition', [SupplyManufacturingController::class, 'composition'])->middleware('can:viewStock');
            Route::get('/stock-orders', [StockOrderController::class, 'index'])->middleware('can:viewStock');
            Route::get('/stage-lists', [StockStageListController::class, 'index']);

            Route::middleware(['stock.manage', 'collaborator.session', 'throttle:stock-mutations'])->group(function () {
                Route::post('/supply-categories', [StockController::class, 'storeCategory']);
                Route::match(['put', 'patch'], '/supply-categories/{category}', [StockController::class, 'updateCategory']);
                Route::post('/supply-subcategories', [StockController::class, 'storeSubcategory']);
                Route::match(['put', 'patch'], '/supply-subcategories/{subcategory}', [StockController::class, 'updateSubcategory']);
                Route::post('/supplies', [StockController::class, 'storeSupply']);
                Route::post('/supplies/{supply}/clone', [StockController::class, 'cloneSupply']);
                Route::post('/supplies/{supply}', [StockController::class, 'updateSupply']);
                Route::match(['put', 'patch'], '/supplies/{supply}', [StockController::class, 'updateSupply']);
                Route::post('/supplies/{supply}/entries', [SupplyEntryController::class, 'store']);
                Route::put('/supplies/{supply}/composition', [SupplyManufacturingController::class, 'updateComposition']);
                Route::post('/supplies/{supply}/manufacture', [SupplyManufacturingController::class, 'manufacture']);
                Route::post('/stock-orders', [StockOrderController::class, 'store']);
                Route::post('/stock-product-orders', [StockOrderController::class, 'storeProduct']);
                Route::post('/movements', [StockController::class, 'storeMovement']);
            });

            Route::patch('/stage-lists/{stockStageList}/items/{item}/adjust', [StockStageListController::class, 'adjust'])
                ->scopeBindings()
                ->middleware(['can:adjustStockFromStageList,stockStageList', 'collaborator.session', 'throttle:stock-mutations']);
        });

        Route::get('/produtos-vhsys', [ProdutosVhsysController::class, 'index'])
            ->middleware(['role:admin,operator', 'can:viewStock']);

        Route::middleware('role:admin,painel')->group(function () {
            Route::get('/factory-panel/items', [FactoryPanelController::class, 'items']);
            Route::get('/factory-panel/orders', [FactoryPanelController::class, 'orders']);
            Route::get('/factory-panel/announcement', [FactoryPanelController::class, 'showAnnouncement']);
        });

        Route::middleware(['role:admin,operator', 'stock.manage'])->group(function () {
            Route::get('/stock/trash', [StockController::class, 'trash']);
            Route::middleware(['collaborator.session', 'throttle:stock-mutations'])->group(function () {
                Route::post('/stock/trash/{type}/{id}/restore', [StockController::class, 'restoreTrashItem']);
                Route::delete('/stock/supplies/{supply}', [StockController::class, 'destroySupply']);
            });
        });

        Route::middleware('role:admin,operator,painel')->group(function () {
            Route::get('/production/order-alerts', [ProductionOrderAlertController::class, 'index']);
            Route::get('/production/change-alerts', [ProductionChangeAlertController::class, 'index']);
        });

        Route::middleware('role:admin,operator')->group(function () {

            Route::post('/collaborator-sessions', [CollaboratorSessionController::class, 'store'])->middleware('throttle:10,1');
            Route::get('/collaborator-sessions/status', [CollaboratorSessionController::class, 'status']);
            Route::delete('/collaborator-sessions/current', [CollaboratorSessionController::class, 'destroy']);

            Route::get('/notifications', [OperatorAdminNotificationController::class, 'index']);
            Route::get('/notifications/admins', [OperatorAdminNotificationController::class, 'admins']);
            Route::post('/notifications', [OperatorAdminNotificationController::class, 'store']);
            Route::get('/notifications/pending', [OperatorAdminNotificationController::class, 'pending']);
            Route::post('/notifications/{notification}/acknowledge', [OperatorAdminNotificationController::class, 'acknowledge'])
                ->middleware('role:admin');
            Route::get('/notifications/operator-inbox', [OperatorAdminNotificationController::class, 'operatorInbox'])
                ->middleware('role:operator');
            Route::post('/notifications/{notification}/respond', [OperatorAdminNotificationController::class, 'respond'])
                ->middleware(['role:operator', 'collaborator.session']);

            // production
            Route::get('/production/dashboard', [ProductionDashboardController::class, 'index']);
            Route::get('/production/activity-logs', [OperatorActivityController::class, 'index'])
                ->middleware('role:operator');
            Route::get('/production/orders-summary', [FactoryPanelController::class, 'operatorOrders']);
            Route::post('/production/order-alerts/acknowledge', [ProductionOrderAlertController::class, 'acknowledge'])
                ->middleware(['role:operator', 'collaborator.session']);
            Route::post('/production/order-alerts/snooze', [ProductionOrderAlertController::class, 'snooze']);
            Route::post('/production/change-alerts/acknowledge', [ProductionChangeAlertController::class, 'acknowledge']);
            Route::get('/dashboard/production', [DashboardController::class, 'production']);
            Route::post('/production/authenticate-badge', [ProductionDashboardController::class, 'authenticateBadge']);
            Route::middleware('collaborator.session')->group(function () {
                Route::post('/production/products/start', [ProductController::class, 'start']);
                Route::post('/production/products/stop', [ProductController::class, 'stop']);
                Route::post('/production/products/pause', [ProductController::class, 'pause']);
                Route::post('/production/products/resume', [ProductController::class, 'resume']);
                Route::post('/production/products/return-previous', [ProductController::class, 'returnToPreviousStage']);
                Route::post('/production/operator/pause-all', [ProductController::class, 'pauseAll']);
                Route::post('/production/operator/resume-all', [ProductController::class, 'resumeAll']);
            });

            Route::prefix('logs')->group(function () {
                Route::post('/', [LogsController::class, 'store']);
            });

            Route::get('/users/{id}', [UsersController::class, 'show']);
            Route::match(['put', 'patch'], '/users/{id}', [UsersController::class, 'update']);
        });

        Route::middleware('role:admin')->group(function () {
            Route::get('/dashboard/production-analysis', ProductionAnalysisController::class);

            Route::apiResource('collaborators', CollaboratorController::class)->only(['index', 'store', 'update']);
            Route::apiResource('collaborator-functions', CollaboratorFunctionController::class)->only(['index', 'store', 'update']);
            Route::get('/notifications/operators', [OperatorAdminNotificationController::class, 'operators']);
            Route::get('/notifications/operator-messages', [OperatorAdminNotificationController::class, 'sentToOperators']);
            Route::post('/notifications/operator-messages', [OperatorAdminNotificationController::class, 'sendToOperators']);
            Route::get('/notifications/templates', [OperatorAdminNotificationController::class, 'templates']);
            Route::post('/notifications/templates', [OperatorAdminNotificationController::class, 'storeTemplate']);
            Route::patch('/notifications/templates/{template}/active', [OperatorAdminNotificationController::class, 'toggleTemplate']);
            Route::post('/produtos-vhsys', [ProdutosVhsysController::class, 'store']);
            Route::post('/produtos-vhsys/{produto}/clone', [ProdutosVhsysController::class, 'clone']);
            Route::post('/produtos-vhsys/sincronizar', [ProdutosVhsysController::class, 'sincronizar']);
            Route::post('/produtos-vhsys/{produto}/convert-to-supply', [ProdutosVhsysController::class, 'convertToSupply']);
            Route::get('/produtos-vhsys/{produto}', [ProdutosVhsysController::class, 'show']);
            Route::put('/produtos-vhsys/{produto}', [ProdutosVhsysController::class, 'update']);
            Route::post('/produtos-vhsys/{produto}/image', [ProdutosVhsysController::class, 'uploadImage']);
            Route::delete('/produtos-vhsys/{produto}/image', [ProdutosVhsysController::class, 'removeImage']);
            Route::delete('/produtos-vhsys/{produto}', [ProdutosVhsysController::class, 'destroy']);
            Route::post('/produtos-vhsys/{produto}/sincronizar', [ProdutosVhsysController::class, 'sincronizarProduto']);
            Route::get('/produtos-vhsys/{produto}/insumos', [ProductSupplyCompositionController::class, 'index']);
            Route::put('/produtos-vhsys/{produto}/insumos', [ProductSupplyCompositionController::class, 'update']);
            Route::post('/produtos-vhsys/{produto}/insumos/clone', [ProductSupplyCompositionController::class, 'clone']);
            Route::get('/produtos-vhsys/{produto}/variations', [VariationController::class, 'productIndex']);
            Route::post('/produtos-vhsys/{produto}/variations', [VariationController::class, 'productStore']);
            Route::post('/produtos-vhsys/{produto}/variations/{variation}', [VariationController::class, 'productUpdate']);
            Route::delete('/produtos-vhsys/{produto}/variations/{variation}', [VariationController::class, 'productDestroy']);
            Route::patch('/produtos-vhsys/{produto}/variations/{variation}/status', [VariationController::class, 'productStatus']);
            Route::post('/produtos-vhsys/{produto}/variations/{variation}/clone', [VariationController::class, 'productClone']);
            Route::post('/produtos-vhsys/{produto}/variations/{variation}/composition/clone', [VariationController::class, 'cloneComposition']);
            Route::patch('/orders/{orderId}/update-notes', [OrdersController::class, 'updateOrderNotes']);
            Route::patch('/orders/{orderId}/priority', [OrdersController::class, 'updatePriority']);
            Route::patch('/products/{productId}/update-notes', [ProductController::class, 'updateProductNotes']);
            Route::delete('/stage-queues/{stageQueue}', [StageQueueController::class, 'destroy']);
            Route::get('/orders/{orderId}/production-stock-assessment', [OrdersController::class, 'productionStockAssessment']);
            Route::patch('/orders/{orderId}/start-production', [OrdersController::class, 'startProduction']);
            Route::get('/admin/orders', [OrdersController::class, 'index'])->name('admin.orders.index');
            Route::patch('/orders/{orderId}/delivery-date', [ProductionDeadlineController::class, 'updateOrder']);
            Route::get('/production/deadline-settings', [ProductionDeadlineController::class, 'settings']);
            Route::put('/production/deadline-settings', [ProductionDeadlineController::class, 'updateSettings']);
            Route::put('/stock/access', [StockController::class, 'updateAccess'])->middleware('throttle:stock-mutations');
            Route::middleware('throttle:stock-mutations')->scopeBindings()->group(function () {
                Route::post('/stock/stage-lists', [StockStageListController::class, 'store']);
                Route::put('/stock/stage-lists/{stockStageList}', [StockStageListController::class, 'update']);
                Route::delete('/stock/stage-lists/{stockStageList}', [StockStageListController::class, 'destroy']);
                Route::post('/stock/stage-lists/{stockStageList}/items', [StockStageListController::class, 'storeItem']);
                Route::delete('/stock/stage-lists/{stockStageList}/items/{item}', [StockStageListController::class, 'destroyItem']);
            });
            Route::put('/factory-panel/announcement', [FactoryPanelController::class, 'updateAnnouncement']);
            Route::get('/dashboard/production-output', [DashboardController::class, 'productionOutput']);
            Route::get('/admin/stage-logs/{stageLog}/checklist', [StageChecklistSubmissionController::class, 'show']);
            Route::post('/stages/{stage}/checklist-items', [StageChecklistItemController::class, 'store']);
            Route::patch('/stages/{stage}/checklist-items/{checklistItem}/check', [StageChecklistItemController::class, 'updateCheck']);
            Route::delete('/stages/{stage}/checklist-items/{checklistItem}', [StageChecklistItemController::class, 'destroy']);
            Route::patch('/users/{user}/stages/{stageId}/new-order-visibility', [UserStageController::class, 'updateNewOrderVisibility']);

            Route::post('/orders/sync-vhsys', [OrdersController::class, 'syncLatestExternalOrders']);
            Route::get('/orders/vhsys-clients', [LocalCustomerOrderController::class, 'clients'])->middleware('throttle:60,1');
            Route::post('/orders/local', [LocalCustomerOrderController::class, 'store'])->middleware('throttle:30,1');
            Route::post('/orders/{orderId}/refresh-vhsys', [OrdersController::class, 'refreshFromVhsys']);
            Route::post('/orders/{orderId}/refresh-vhsys/preview', [OrdersController::class, 'previewVhsysNewItems']);
            Route::post('/orders/{orderId}/refresh-vhsys/add-items', [OrdersController::class, 'addVhsysNewItems']);

            Route::get('/labels/production', [LabelController::class, 'production']);
            Route::post('/labels/print-events', [LabelController::class, 'storePrintEvents']);
            Route::post('/admin/orders/{orderId}/cancel', [OrdersController::class, 'cancel']);
            Route::patch('/orders/{orderId}/invoice-issued', [OrdersController::class, 'updateInvoiceIssued']);
            Route::patch('/orders/{orderId}/admin-pause', [OrdersController::class, 'updateAdminPause']);
            Route::patch('/products/{productId}/admin-pause', [OrdersController::class, 'updateProductAdminPause']);
        });

        Route::middleware('role:admin')->group(function () {

            Route::prefix('users')->group(function () {
                Route::get('/', [UsersController::class, 'index']);
                Route::post('/', [UsersController::class, 'store']);
            });

            Route::prefix('logs')->group(function () {
                Route::get('/', [LogsController::class, 'index']);
                Route::get('/{id}', [LogsController::class, 'show']);
                Route::post('/', [LogsController::class, 'store']);
            });

            Route::get('/admin/painel', function (Request $request) {
                return response()->json([
                    'ok' => true,
                    'message' => 'Bem-vindo ao painel de administração!',
                    'user' => [
                        'login' => $request->user()->login,
                        'role' => $request->user()->role,
                    ],
                ]);
            });
        });
    });
});
