<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;

class BearerFromCookie
{
    public function handle(Request $request, Closure $next)
    {
        // Se não tiver Authorization header, mas tiver o cookie "access_token"
        if (!$request->bearerToken() && $request->hasCookie('access_token')) {
            $token = $request->cookie('access_token');
            $request->headers->set('Authorization', 'Bearer ' . $token);

        
        }
        
        return $next($request);
    }
}
