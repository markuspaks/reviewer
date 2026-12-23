<?php

namespace App\Console\Commands;

use App\Services\Bitbucket;
use Illuminate\Console\Command;

class SendEmails extends Command
{
    protected $signature = 'send-emails';

    protected $description = 'Email everyone the tickets in review that are assigned to them';

    public function handle(Bitbucket $bitbucket): int
    {
        // Reads the local copy made by reviewer:sync, so no Bitbucket credentials are needed here.
        $users = $bitbucket->getAllUsers();
        $usersWithTickets = $bitbucket->getUsersWithTicketsInReview($users);

        $sendEmails = new \App\Services\SendEmails();
        $sendEmails->sendEmails($usersWithTickets);

        return 0;
    }
}
