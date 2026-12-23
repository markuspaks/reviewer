<?php

namespace App\Services;

use App\Mail\TicketsInReview;
use Illuminate\Support\Facades\Mail;

class SendEmails
{
    public function sendEmails(array $users): void
    {
        foreach ($users as $user) {
            if (!count($user['tickets'])) {
                continue;
            }

            if (!$user['email']) {
                continue;
            }

            Mail::to($user['email'])->send(new TicketsInReview($user));
        }
    }
}
