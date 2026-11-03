<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAdmin
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */

    /** Same rule as the top of manage_accounts.php: an admin whose account is Active. */
    public function handle(Request $request, Closure $next): Response
    {

        $user = $request->user();

        $isAdmin = $user
            && strtolower((string) $user->role) === 'admin'
            && strtolower((string) $user->status) === 'active';

        abort_unless($isAdmin, 403, 'You are not allowed to open this page.');

        return $next($request);

    }
}
