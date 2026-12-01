<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class VerifyOdooApiKey
{
    public function handle(Request $request, Closure $next)
    {
        $expected = (string) config('services.odoo.api_key');
        $provided = (string) $request->header('X-Api-Key');

        if ($expected === '' || ! hash_equals($expected, $provided)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized', 'data' => null], 401);
        }

        return $next($request);
    }
}