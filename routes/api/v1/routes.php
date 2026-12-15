<?php

use Illuminate\Support\Facades\Route;


use App\Http\Controllers\Api\V1\UsersController;
use App\Http\Controllers\Api\V1\LogsController;
use App\Http\Controllers\Api\V1\OrdersController;
use App\Http\Controllers\Api\V1\StageController;
use App\Http\Controllers\Api\V1\StageChecklistItemController;
use App\Http\Controllers\Api\V1\StageChecklistSubmissionController;
use App\Http\Controllers\Api\V1\StageQueueController;
use App\Http\Controllers\Api\V1\StageQueueStageController;
use App\Http\Controllers\Api\V1\StageQueueParallelStageController;
use App\Http\Controllers\Api\V1\UserStageController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\ProductionDashboardController;
use App\Http\Controllers\Api\V1\LabelController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\ElectronPrintQueueController;
use App\Http\Controllers\Api\V1\FactoryPanelController;
use App\Http\Controllers\Api\V1\SupportWidgetController;

use App\Http\Controllers\AuthController;
use Illuminate\Http\Request;

Route::group([],function () {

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
   


    //Orders 
    Route::get('/orders', [OrdersController::class, 'index']);

    Route::patch('/orders/{orderId}/update-notes', [OrdersController::class, 'updateOrderNotes']);
    Route::patch('/orders/{orderId}/priority', [OrdersController::class, 'updatePriority']);
    Route::patch('/orders/{orderId}/start-production', [OrdersController::class, 'startProduction']);


    //production 
    Route::post('/production/products/start', [ProductController::class, 'start']);
    Route::post('/production/products/stop', [ProductController::class, 'stop']);
    Route::post('/production/products/pause', [ProductController::class, 'pause']);
    Route::post('/production/products/resume', [ProductController::class, 'resume']);
    Route::post('/production/products/return-previous', [ProductController::class, 'returnToPreviousStage']);
    Route::post('/production/operator/pause-all', [ProductController::class, 'pauseAll']);
    Route::post('/production/operator/resume-all', [ProductController::class, 'resumeAll']);

      // Stages
    Route::apiResource('stages', StageController::class);


    //products 
    Route::patch('/products/{productId}/update-notes', [ProductController::class, 'updateProductNotes']);
    Route::patch('/products/{productId}/update-stage-queue', [ProductController::class, 'updateProductStageQueue']);
    Route::get('/products/{productId}/queue-sequence', [ProductController::class, 'queueSequence']);
    Route::put('/products/{productId}/queue-sequence', [ProductController::class, 'updateQueueSequence']);

    // Queues
    Route::apiResource('stage-queues', StageQueueController::class);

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

        Route::middleware('role:admin,painel')->group(function () {
            Route::get('/factory-panel/items', [FactoryPanelController::class, 'items']);
            Route::get('/factory-panel/orders', [FactoryPanelController::class, 'orders']);
        });

        Route::middleware('role:admin,operator')->group(function () {
         

            //production
            Route::get('/production/dashboard', [ProductionDashboardController::class, 'index']);
            Route::get('/dashboard/production', [DashboardController::class, 'production']);
            Route::post('/production/authenticate-badge', [ProductionDashboardController::class, 'authenticateBadge']);
            Route::post('/production/products/start', [ProductController::class, 'start']);
            Route::post('/production/products/stop', [ProductController::class, 'stop']);
            Route::post('/production/products/pause', [ProductController::class, 'pause']);
            Route::post('/production/products/resume', [ProductController::class, 'resume']);
            Route::post('/production/products/return-previous', [ProductController::class, 'returnToPreviousStage']);
            Route::post('/production/operator/pause-all', [ProductController::class, 'pauseAll']);
            Route::post('/production/operator/resume-all', [ProductController::class, 'resumeAll']);

            Route::prefix('logs')->group(function () {
                Route::post('/', [LogsController::class, 'store']);
            });

            Route::get('/users/{id}', [UsersController::class, 'show']);
            Route::match(['put', 'patch'], '/users/{id}', [UsersController::class, 'update']);
        });

        Route::middleware('role:admin')->group(function () {
            Route::get('/dashboard/production-output', [DashboardController::class, 'productionOutput']);
            Route::get('/admin/stage-logs/{stageLog}/checklist', [StageChecklistSubmissionController::class, 'show']);
            Route::post('/stages/{stage}/checklist-items', [StageChecklistItemController::class, 'store']);
            Route::patch('/stages/{stage}/checklist-items/{checklistItem}/check', [StageChecklistItemController::class, 'updateCheck']);
            Route::delete('/stages/{stage}/checklist-items/{checklistItem}', [StageChecklistItemController::class, 'destroy']);

            Route::post('/orders/sync-vhsys', [OrdersController::class, 'syncLatestExternalOrders']);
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
                        'role'  => $request->user()->role,
                    ],
                ]);
            });
        });


    });
});
