<?php

use Illuminate\Support\Facades\Route;

// rota de sanity check
Route::get('/ping', fn () => ['ok' => true]);

// todas as rotas da v1
Route::prefix('v1')->group(function () {
    require __DIR__.'/api/v1/routes.php';
});
