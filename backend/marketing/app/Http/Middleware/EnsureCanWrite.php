<?php

namespace App\Http\Middleware;

use App\Enums\Role;
use Closure;
use Illuminate\Http\Request;

/**
 * A viewer can look but not change anything: every request that is not a plain read is refused for them. Three requests are never refused:
 * signing out, changing one's own account, and the previews, which are POSTs only because they carry a lot of data.
 */
class EnsureCanWrite
{
    /** Requests that only read or only belong to the person themselves. */
    protected const ALWAYS = ['api/logout', 'api/account', 'api/campaigns/preview', 'api/segments/preview'];

    public function handle(Request $request, Closure $next)
    {
        if (! $request->isMethodSafe() && ! in_array($request->path(), self::ALWAYS, true) && ! str_starts_with($request->path(), 'api/two-factor')) { // a viewer protects their own sign-in too
            abort_unless($request->user()?->hasRole(Role::Editor), 403, 'You have read-only access, so you cannot change anything. Ask an admin to make you an editor.');
        }

        return $next($request);
    }
}
