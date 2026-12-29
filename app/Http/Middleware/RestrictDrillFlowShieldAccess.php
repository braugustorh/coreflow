<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RestrictDrillFlowShieldAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        if (
            ($request->is('drillflow/shield/*') || $request->routeIs('filament.drillflow.resources.shield.*'))
            && ! $request->user()?->hasRole(config('filament-shield.super_admin.name', 'super_admin'))
        ) {
            abort(403);
        }

        return $next($request);
    }
}
