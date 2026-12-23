<?php

namespace App\Console\Commands;

use App\Services\Bitbucket;
use Illuminate\Console\Command;

class SendEmails extends Command
{
    protected $signature = 'send-emails';

    protected $description = 'Send emails for all pull requests';

    public function handle(Bitbucket $bitbucket): int
    {
        // Reads the local copy made by reviewer:sync, so no Bitbucket credentials are needed here.
        $users = $bitbucket->getAllUsers();
        $usersWithPullRequests = $bitbucket->getUsersWithAssignedPullRequests($users);

        $sendEmails = new \App\Services\SendEmails();
        $sendEmails->sendEmails($usersWithPullRequests);

        return 0;
    }
}
