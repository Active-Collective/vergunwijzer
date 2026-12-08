<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTokenIsValid
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $key = (string) config('services.webhook.api_key');

        if ($key === '' || ! hash_equals($key, (string) $request->header('x-api-key'))) {
            return response('Forbidden', 403);
        }

        return $next($request);
    }
}
