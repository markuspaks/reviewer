<?php

namespace App\Mcp\Tools\Concerns;

use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;

trait RequiresPermission
{
    /** Called by the server when listing tools, for the authenticated user. */
    public function shouldRegister(): bool
    {
        return Gate::allows($this->permission);
    }

    protected function denied(Request $request, ?string $permission = null): ?Response
    {
        $permission ??= $this->permission;
        if ($request->user()?->can($permission)) {
            return null;
        }

        return Response::error(sprintf(
            'Your Reviewer login (%s) lacks the "%s" permission for %s. A configuration manager assigns roles on %s',
            $request->user()?->name ?? 'unknown',
            $permission,
            $this->name,
            url('configuration') . '#users',
        ));
    }

    /**
     * Refuses repositories of workspaces the user isn't a member of (see App\Auth\Access).
     */
    protected function deniedRepository(Request $request, string ...$repositories): ?Response
    {
        $access = $request->user()->access();
        foreach ($repositories as $repository) {
            if (!$access->canSeeRepository($repository)) {
                return Response::error($access->workspaceRefusal($repository));
            }
        }

        return null;
    }
}
