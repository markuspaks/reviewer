<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A pull request's pages are only for the members of its workspace (see App\Auth\Access).
 */
class RequireWorkspaceAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $access = $request->user()->access();
        $workspace = (string) $request->route('workspace');
        if ($access->canSeeWorkspace($workspace)) {
            return $next($request);
        }

        $message = $access->workspaceRefusal($workspace . '/' . $request->route('repository'));
        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 403);
        }

        abort(403, $message);
    }
}
