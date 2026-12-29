<?php

namespace Tests\Concerns;

use App\Auth\Role;
use App\Models\BitbucketUser;
use App\Models\JiraProject;
use App\Models\User;

trait CreatesUsers
{
    /**
     * A login with the given roles (every role by default), as a synced Bitbucket member would have.
     *
     * @param string[] $roles
     */
    protected function user(array $roles = Role::ALL, string $email = 'jane@example.com', string $name = 'Jane'): User
    {
        $user = new User(['name' => $name, 'email' => $email]);
        $user->uuid = $email === 'jane@example.com' ? '0b2f1c7e-1111-4222-8333-444455556666' : fake()->uuid();
        $user->password = 'secret-password';
        $user->save();
        $user->syncRoles($roles);

        return $user;
    }

    /**
     * Makes the user a member of the workspaces who may browse the Jira projects, as the sync would have found them.
     *
     * @param string[] $workspaces workspace slugs
     * @param array<string, string[]> $projects project prefixes per Jira site
     */
    protected function withAccess(User $user, array $workspaces, array $projects = []): User
    {
        $member = BitbucketUser::firstOrNew(['uuid' => '{' . $user->uuid . '}']);
        $member->account_id ??= 'acc:' . $user->uuid;
        $member->nickname ??= $user->name;
        $member->data ??= ['uuid' => '{' . $user->uuid . '}', 'account_id' => $member->account_id, 'nickname' => $user->name, 'links' => ['avatar' => ['href' => '']]];
        $member->workspaces = $workspaces;
        $member->save();

        foreach ($projects as $site => $prefixes) {
            foreach ($prefixes as $prefix) {
                $project = JiraProject::firstOrNew(['site' => $site, 'key' => $prefix]);
                $project->account_ids = [...$project->account_ids ?? [], $member->account_id];
                $project->save();
            }
        }

        return $user;
    }
}
