<?php

namespace App\Http\Middleware;

use App\Enums\Role;
use Closure;
use Illuminate\Http\Request;

/**
 * Lets a request through only for a user whose role is at least the one named: `role:admin` allows admins and owners.
 * Roles are viewer < editor < admin < owner (see App\Enums\Role).
 */
class EnsureRole
{
    public function handle(Request $request, Closure $next, string $role = 'admin')
    {
        $needed = Role::from(strtoupper($role));
        abort_unless($request->user()?->hasRole($needed), 403, 'Only '.($needed === Role::Owner ? 'the owner' : 'an '.strtolower($needed->value).' or the owner').' can do this.');

        return $next($request);
    }
}
