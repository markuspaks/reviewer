<?php

namespace App\Providers;

use App\Auth\Permission;
use App\Models\User;
use App\Services\Jira;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // One instance per request, so each Jira issue is fetched only once.
        $this->app->singleton(Jira::class);
    }

    public function boot(): void
    {
        RateLimiter::for('login', fn(Request $request) => Limit::perMinute(5)->by(
            mb_strtolower((string) $request->input('email')) . '|' . $request->ip()
        ));

        foreach (Permission::all() as $permission) {
            Gate::define($permission, fn(User $user) => $user->hasPermission($permission));
        }
        Gate::define(Permission::MCP_CONNECT, fn(User $user) => $user->hasMcpPermission());
        Gate::define(Permission::BITBUCKET_TOKEN, fn(User $user) => $user->can(Permission::PULL_REQUESTS_VIEW)
            || $user->can(Permission::COMMENTS_RESOLVE));
    }
}
