<?php

namespace App\Services;

use App\Mail\TicketsInReview;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

class SendEmails
{
    public function sendEmails(array $users): void
    {
        foreach ($users as $user) {
            if (!$user['email']) {
                continue;
            }

            // The email lists what the user sees on the Reviews page: the tickets and workspaces they have access to.
            $login = User::find(trim($user['uuid'], '{}'));
            $user['tickets'] = $login?->access()->visibleGroups($user['tickets']) ?? [];
            if (!count($user['tickets'])) {
                continue;
            }

            Mail::to($user['email'])->send(new TicketsInReview($user));
        }
    }
}
