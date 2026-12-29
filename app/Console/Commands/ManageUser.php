<?php

namespace App\Console\Commands;

use App\Auth\Role;
use App\Auth\Roles;
use App\Models\BitbucketUser;
use App\Models\User;
use App\Services\Jira;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Support\Facades\Validator;

/**
 * Create a login, set a new password for one, or change its roles. Users are Bitbucket workspace members (as synced),
 * so their unsent comments, viewed files and approvals line up with Bitbucket.
 */
class ManageUser extends Command
{
    protected $signature = 'reviewer:user
        {email : Login email}
        {--member= : Bitbucket member (nickname or display name), when the user does not exist yet and Jira does not find them by the email}
        {--generate : Generate a password and print it, instead of asking for one}
        {--role=* : Roles to give (replacing the current ones): developer, reviewer, code-rules-manager, review-rules-manager, configuration-manager. The first login gets every role, later new ones are reviewers}
        {--keep-password : Change only the roles}';

    protected $description = 'Create a Reviewer login, set a new password for one, or change its roles';

    public function handle(): int
    {
        $email = trim($this->argument('email'));
        if (Validator::make(['email' => $email], ['email' => 'email'])->fails()) {
            $this->error("\"$email\" isn't an email address.");
            return self::FAILURE;
        }

        $user = User::where('email', $email)->first();
        if ($user === null) {
            $user = $this->newUser($email);
            if ($user === null) {
                return self::FAILURE;
            }
        } elseif ($this->option('member')) {
            $this->warn("$email already exists ({$user->name}); --member is ignored.");
        }

        $created = !$user->exists;
        $roles = $this->option('role');
        if ($this->option('keep-password') && $created) {
            $this->error("$email is new: it needs a password (drop --keep-password).");
            return self::FAILURE;
        }
        if ($this->option('keep-password') && $roles === []) {
            $this->error('Pass the roles to set with --role.');
            return self::FAILURE;
        }

        $password = null;
        if (!$this->option('keep-password')) {
            $password = $this->option('generate') ? Str::password(20, symbols: false) : $this->askPassword();
            if ($password === null) {
                return self::FAILURE;
            }
            $user->password = $password;
        }
        $user->save();

        if ($created && $roles === []) {
            $roles = Roles::defaultForNewUser();
        }
        if ($roles !== []) {
            try {
                Roles::assign($user, $roles);
            } catch (\InvalidArgumentException $e) {
                $this->error($e->getMessage());
                return self::FAILURE;
            }
        }

        $this->info(($created ? 'Created' : 'Updated') . " the login for {$user->name} ($email).");
        if ($password !== null && $this->option('generate')) {
            $this->line("Password: $password");
        }
        $this->line('Roles: ' . implode(', ', array_map(fn(string $role) => Role::LABELS[$role], $user->roleNames())));
        $this->line('They add their own Bitbucket API token on the Configuration page after logging in.');

        return self::SUCCESS;
    }

    protected function newUser(string $email): ?User
    {
        $members = BitbucketUser::orderBy('nickname')->get();
        if ($members->isEmpty()) {
            $this->error('No Bitbucket members synced yet: run php artisan reviewer:sync first.');
            return null;
        }

        $label = fn(BitbucketUser $member) => trim(($member->data['display_name'] ?? $member->nickname) . ' (' . $member->nickname . ')');
        $wanted = $this->option('member');
        if ($wanted !== null) {
            $member = $members->first(fn(BitbucketUser $member) => strcasecmp($member->nickname, $wanted) === 0
                || strcasecmp($member->data['display_name'] ?? '', $wanted) === 0);
            if ($member === null) {
                $this->error("No Bitbucket member \"$wanted\". Members: " . $members->map($label)->join(', '));
                return null;
            }
        } elseif (($member = $this->memberByEmail($email, $members)) !== null) {
            $this->line("Found {$label($member)} by the email in Jira.");
        } elseif ($this->input->isInteractive()) {
            $choice = $this->choice("$email is new. Which Bitbucket member is it?", $members->map($label)->values()->all());
            $member = $members->first(fn(BitbucketUser $member) => $label($member) === $choice);
        } else {
            $this->error("$email is new: pass --member=<Bitbucket nickname>.");
            return null;
        }

        $uuid = trim($member->uuid, '{}');
        if (($existing = User::find($uuid)) !== null) {
            if ($existing->email && $existing->email !== $email) {
                $this->error("{$label($member)} already has a login with another email ({$existing->email}). Use that email, or change it on the Configuration page.");
                return null;
            }
            $existing->email = $email;
            return $existing;
        }

        $user = new User();
        $user->uuid = $uuid;
        $user->name = $member->data['display_name'] ?? $member->nickname;
        $user->email = $email;

        return $user;
    }

    /**
     * The member whose Atlassian account Jira finds by the email; null unless it is exactly one.
     *
     * @param Collection<int, BitbucketUser> $members
     */
    protected function memberByEmail(string $email, Collection $members): ?BitbucketUser
    {
        $accountIds = app(Jira::class)->findAccountIdsByEmail($email);
        $found = $members->filter(fn(BitbucketUser $member) => $member->account_id !== null && in_array($member->account_id, $accountIds, true));

        return $found->count() === 1 ? $found->first() : null;
    }

    protected function askPassword(): ?string
    {
        if (!$this->input->isInteractive()) {
            $this->error('Run it interactively to type a password, or pass --generate.');
            return null;
        }

        $password = (string) $this->secret('Password (at least 8 characters)');
        $validator = Validator::make(['password' => $password], ['password' => ['required', Password::min(8)]]);
        if ($validator->fails()) {
            $this->error($validator->errors()->first('password'));
            return null;
        }
        if ($this->secret('Repeat the password') !== $password) {
            $this->error("The passwords don't match.");
            return null;
        }

        return $password;
    }
}
