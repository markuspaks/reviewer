<?php

namespace App\Auth;

use App\Models\User;

class Home
{
    public static function url(User $user): string
    {
        return match (true) {
            $user->can(Permission::PULL_REQUESTS_LIST) => url('/'),
            $user->can(Permission::TICKETS_LIST) => url('develop'),
            $user->can(Permission::AGENT_FILES_VIEW) => url('files'),
            $user->can(Permission::NOTIFICATIONS_VIEW) => url('notifications'),
            default => url('configuration'),
        };
    }
}
