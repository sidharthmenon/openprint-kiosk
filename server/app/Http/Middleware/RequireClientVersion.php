<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** API-03: agents older than the configured minimum get 426 and show "Update required". */
class RequireClientVersion
{
    public function handle(Request $request, Closure $next): Response
    {
        $version = (string) $request->header('X-Client-Version', '0');

        if (version_compare($version, config('print.min_client_version'), '<')) {
            return response()->json(['message' => 'Update required'], 426);
        }

        return $next($request);
    }
}
