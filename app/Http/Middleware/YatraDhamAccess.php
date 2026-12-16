<?php

namespace App\Http\Middleware;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Closure;

class YatraDhamAccess {

    public function handle($request, Closure $next) {
        if ($request->header('X-API-Key') !== env('YATRA_API_KEY')) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthorized action.'
            ], 403);
        }
        return $next($request);
    }
}