<?php

declare(strict_types=1);

namespace GeneaLabs\LaravelModelCaching\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class BypassModelCacheMiddleware
{
    public function handle(Request $request, Closure $next): mixed
    {
        return app('model-cache')->runDisabled(static fn (): mixed => $next($request));
    }
}
