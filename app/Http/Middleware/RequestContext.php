<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class RequestContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $id = (string) Str::uuid();
        $request->attributes->set('request_id', $id);
        Log::withContext(['request_id' => $id]);
        $previousLocale = app()->getLocale();
        app()->setLocale($request->header('X-ALMS-Language') === 'ur' ? 'ur' : 'en');

        try {
            $response = $next($request);
            $response->headers->set('X-Request-ID', $id);
            if ($request->is('api', 'api/*')) {
                Log::info('API request', [
                    'method' => $request->method(),
                    'route' => $request->route()?->uri() ?? 'unmatched',
                    'status' => $response->getStatusCode(),
                ]);
            }

            return $response;
        } finally {
            app()->setLocale($previousLocale);
            Log::withoutContext(['request_id']);
        }
    }
}
