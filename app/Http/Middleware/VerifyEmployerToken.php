<?php

namespace App\Http\Middleware;

use App\Services\Employer\EmployerAccounts;
use Closure;
use Illuminate\Http\Request;

/**
 * Employer-portal session: the portal forwards the employer's bearer token in X-Employer-Token
 * (the Authorization header already carries the shared portal key on some hosts). Attaches the
 * CompanyUser to the request as 'employer'.
 */
class VerifyEmployerToken
{
    public function handle(Request $request, Closure $next)
    {
        $plain = (string) ($request->header('X-Employer-Token') ?: '');
        $user = app(EmployerAccounts::class)->authenticate($plain !== '' ? $plain : null);

        if (! $user) {
            return response()->json(['message' => 'unauthenticated'], 401);
        }

        $request->attributes->set('employer', $user);
        $request->attributes->set('employer_token', $plain);

        return $next($request);
    }
}
