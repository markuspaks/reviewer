<?php

namespace App\Auth;

use App\Models\BitbucketUser;
use App\Models\JiraIssue;
use App\Models\JiraProject;
use App\Models\PullRequest;
use App\Models\PullRequestGroup;
use App\Models\User;
use App\Services\Jira;
use Illuminate\Support\Facades\Cache;

/**
 * What of Bitbucket and Jira a user sees here, which is what their Atlassian account sees there: the workspaces they
 * are a member of and the Jira projects they may browse, as the sync last read them. Roles say what a user may do
 * (Permission); this says to which workspaces and projects. Unknown means no: before the first full sync nobody sees
 * anything.
 */
class Access
{
    /** How long an answer asked from Jira (for a project without synced issues) is kept. */
    protected const ASKED_FOR_SECONDS = 600;

    protected BitbucketUser|null|false $member = false;

    /** @var array<string, string[]>|null account IDs per "site project" */
    protected ?array $projects = null;

    public function __construct(protected User $user)
    {
    }

    /**
     * @return string[] slugs of the user's workspaces
     */
    public function workspaces(): array
    {
        return $this->member()?->workspaces ?? [];
    }

    public function canSeeWorkspace(string $workspace): bool
    {
        return in_array(mb_strtolower($workspace), array_map(mb_strtolower(...), $this->workspaces()), true);
    }

    /**
     * @param string $repository workspace/repository
     */
    public function canSeeRepository(string $repository): bool
    {
        return $this->canSeeWorkspace(explode('/', $repository, 2)[0]);
    }

    /**
     * @param string $project project prefix, e.g. ABC
     */
    public function canSeeProject(string $site, string $project): bool
    {
        $accountId = $this->member()?->account_id;
        if ($accountId === null) {
            return false;
        }

        $site = rtrim($site, '/');
        $this->projects ??= JiraProject::all()->mapWithKeys(fn(JiraProject $p) => ["$p->site $p->key" => $p->account_ids])->all();
        if (array_key_exists("$site $project", $this->projects)) {
            return in_array($accountId, $this->projects["$site $project"], true);
        }

        // A project without synced issues (a ticket an agent asks for): Jira is asked, and no answer means no.
        if (!app(Jira::class)->isConfigured()) {
            return false;
        }
        $cacheKey = 'jira-browse:' . sha1("$site $project $accountId");
        $allowed = Cache::get($cacheKey);
        if ($allowed === null) {
            $allowed = app(Jira::class)->canBrowseProject($site, $project, $accountId);
            if ($allowed !== null) {
                Cache::put($cacheKey, $allowed, self::ASKED_FOR_SECONDS);
            }
        }

        return $allowed === true;
    }

    /**
     * @return array<string, string[]> prefixes of the projects with synced issues that the user may browse, per site
     */
    public function projects(): array
    {
        $accountId = $this->member()?->account_id;

        $projects = [];
        foreach ($accountId === null ? [] : JiraProject::orderBy('site')->orderBy('key')->get() as $project) {
            if (in_array($accountId, $project->account_ids, true)) {
                $projects[$project->site][] = $project->key;
            }
        }

        return $projects;
    }

    /**
     * Why the user doesn't get a ticket, for an error message.
     *
     * @param string[] $sites the Jira sites it was looked for on
     */
    public function ticketRefusal(string $key, array $sites): string
    {
        return "Your Atlassian account ({$this->user->name}) may not browse the Jira project " . strstr($key, '-', true)
            . ($sites ? ' on ' . implode(' or ', $sites) : '') . ", so Reviewer doesn't give you $key. "
            . 'It reads who may browse a project from Jira every ' . config('reviewer.full_sync_minutes') . ' minutes.';
    }

    /**
     * @param string $key issue key, e.g. ABC-123
     */
    public function canSeeTicket(string $site, string $key): bool
    {
        return $this->canSeeProject($site, (string) strstr($key, '-', true));
    }

    public function canSeeIssue(JiraIssue $issue): bool
    {
        return $this->canSeeTicket($issue->site, $issue->key);
    }

    /**
     * The tickets the user can see, each with only the pull requests of the user's workspaces.
     *
     * @param PullRequestGroup[] $groups
     * @return PullRequestGroup[]
     */
    public function visibleGroups(array $groups): array
    {
        $visible = [];
        foreach ($groups as $group) {
            if ($this->canSeeIssue($group->getIssue())) {
                $visible[] = $group->filter(fn(PullRequest $pullRequest) => $this->canSeeWorkspace($pullRequest->getWorkspace()));
            }
        }

        return $visible;
    }

    /**
     * Whether the member shares a workspace with the user.
     *
     * @param array $member workspace member, see Bitbucket::getAllUsers()
     */
    public function sharesWorkspaceWith(array $member): bool
    {
        return array_intersect($member['workspaces'] ?? [], $this->workspaces()) !== [];
    }

    /**
     * Why the user doesn't get a repository, for an error message.
     */
    public function workspaceRefusal(string $repository): string
    {
        $workspace = explode('/', $repository, 2)[0];

        return "Your Atlassian account ({$this->user->name}) isn't a member of the Bitbucket workspace \"$workspace\", so Reviewer "
            . "doesn't give you $repository. It reads the memberships from Bitbucket every "
            . config('reviewer.full_sync_minutes') . ' minutes.';
    }

    protected function member(): ?BitbucketUser
    {
        if ($this->member === false) {
            $uuid = trim($this->user->uuid, '{}');
            $this->member = BitbucketUser::find('{' . $uuid . '}') ?? BitbucketUser::find($uuid);
        }

        return $this->member;
    }
}
