<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();

        // An acting supervisor (2026-12-07) reaches every area a supervisor does, alongside their own role's
        $actingSupervisor = $user !== null && in_array('supervisor', $roles, true) && $user->isActingSupervisor();

        if ($user === null || (! in_array($user->role, $roles, true) && ! $actingSupervisor)) {
            abort(403, 'You do not have access to this area.');
        }

        return $next($request);
    }
}
