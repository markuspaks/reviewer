<?php

namespace App\Services;

use App\Models\BitbucketUser;
use App\Models\JiraIssue;
use App\Models\PullRequest;
use App\Models\PullRequestGroup;
use App\Models\PullRequestSnapshot;
use App\Models\User;

/**
 * Bitbucket data for the pages, read from the local copy that the sync keeps fresh (see Sync).
 * Nothing here calls the Bitbucket API.
 */
class Bitbucket
{
    protected ?array $pullRequests = null;

    protected ?array $users = null;

    /** @var PullRequestGroup[]|null */
    protected ?array $ticketsInReview = null;

    /**
     * Open pull requests, most recently updated first.
     *
     * @return PullRequest[]
     */
    public function getAllPullRequests(): array
    {
        if ($this->pullRequests !== null) {
            return $this->pullRequests;
        }

        return $this->pullRequests = PullRequestSnapshot::query()
            ->orderByDesc('pull_request_updated_on')
            ->get()
            ->map(fn(PullRequestSnapshot $snapshot) => new PullRequest(
                $this,
                $snapshot->data,
                $snapshot->comments ?? [],
                $snapshot->last_pipeline,
                $snapshot->diffstat,
            ))
            ->all();
    }

    /**
     * Workspace members keyed by uuid, with the email saved on the Configuration page.
     */
    public function getAllUsers(): array
    {
        if ($this->users !== null) {
            return $this->users;
        }

        $emails = User::pluck('email', 'uuid');

        $users = [];
        foreach (BitbucketUser::orderBy('nickname')->get() as $bitbucketUser) {
            $user = $bitbucketUser->data;
            $user['workspaces'] = $bitbucketUser->workspaces ?? [];
            $user['email'] = $emails[str_replace(['{', '}'], '', $bitbucketUser->uuid)] ?? null;
            $users[$bitbucketUser->uuid] = $user;
        }

        return $this->users = $users;
    }

    /**
     * Workspace member with the given Atlassian account ID (shared by Bitbucket and Jira).
     */
    public function findUserByAccountId(string $accountId): ?array
    {
        foreach ($this->getAllUsers() as $user) {
            if (($user['account_id'] ?? null) === $accountId) {
                return $user;
            }
        }

        return null;
    }

    /**
     * The workspace member that a Jira user is. Someone who isn't a member is described like one, without a uuid.
     */
    public function getJiraUser(array $jiraUser): array
    {
        return $this->findUserByAccountId($jiraUser['accountId']) ?? [
            'uuid' => null,
            'account_id' => $jiraUser['accountId'],
            'nickname' => $jiraUser['displayName'] ?? $jiraUser['accountId'],
            'display_name' => $jiraUser['displayName'] ?? null,
            'links' => ['avatar' => ['href' => $jiraUser['avatarUrls']['48x48'] ?? null]],
        ];
    }

    public function getUsers(?array $uuidsFilter = null): array
    {
        return array_filter($this->getAllUsers(), fn($key) => in_array($key, $uuidsFilter), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Tickets in review with their open pull requests, most recently updated first.
     *
     * @return PullRequestGroup[]
     */
    public function getTicketsInReview(): array
    {
        return $this->ticketsInReview ??= PullRequestGroup::fromIssues(
            JiraIssue::where('is_finished', false)->get()->filter(fn(JiraIssue $issue) => $issue->isInReview()),
            $this->getAllPullRequests(),
            $this,
        );
    }

    /**
     * The users, each with the "tickets" in review that are assigned to them.
     *
     * @param PullRequestGroup[]|null $tickets the tickets to pick from; every ticket in review by default
     * @return array<string, array>
     */
    public function getUsersWithTicketsInReview(array $users, ?array $tickets = null): array
    {
        foreach ($users as $uuid => $user) {
            $users[$uuid]['tickets'] = array_values(array_filter(
                $tickets ?? $this->getTicketsInReview(),
                fn(PullRequestGroup $ticket) => $ticket->isAssignedTo([$uuid]),
            ));
        }

        return $users;
    }
}
