<?php

namespace App\Http\Middleware;

use App\Models\StockSetting;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureStockManagement
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(
            StockSetting::current()->userCanManage($request->user()),
            403,
            'Você pode consultar o estoque, mas não possui permissão para alterá-lo.'
        );

        return $next($request);
    }
}
