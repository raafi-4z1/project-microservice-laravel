<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class CatatRequest
{
    public function handle(Request $request, Closure $next): Response
    {
        Log::info('Incoming request', ['ip' => $request->ip(), 'path' => $request->path(), 'method' => $request->method()]);

        return $next($request);
    }
}
