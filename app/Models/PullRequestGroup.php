<?php

namespace App\Models;

use App\Services\Bitbucket;
use App\Services\Jira;
use Illuminate\Support\Carbon;

/**
 * A Jira issue with its open pull requests, if it has any.
 */
class PullRequestGroup
{
    /**
     * @param PullRequest[] $pullRequests newest first
     */
    public function __construct(
        protected JiraIssue $issue,
        protected array $pullRequests,
        protected Bitbucket $bitbucket,
    ) {
    }

    /**
     * One group per issue, most recently updated first. Pull requests of other issues are left out. Issues are matched
     * by site and key, since two sites can have the same key.
     *
     * @param iterable<JiraIssue> $issues
     * @param PullRequest[] $pullRequests newest first
     * @return PullRequestGroup[]
     */
    public static function fromIssues(iterable $issues, array $pullRequests, Bitbucket $bitbucket): array
    {
        $byIssue = [];
        foreach ($pullRequests as $pullRequest) {
            if (($issueKey = $pullRequest->getJiraIssueKey()) !== null) {
                $byIssue[app(Jira::class)->siteUrl($pullRequest->getWorkspace()) . ' ' . $issueKey][] = $pullRequest;
            }
        }

        $groups = [];
        foreach ($issues as $issue) {
            $groups[] = new self($issue, $byIssue["$issue->site $issue->key"] ?? [], $bitbucket);
        }
        usort($groups, fn(self $a, self $b) => $b->getUpdatedOn() <=> $a->getUpdatedOn());

        return $groups;
    }

    /**
     * The group with only the pull requests that match.
     *
     * @param callable(PullRequest): bool $matches
     */
    public function filter(callable $matches): self
    {
        return new self($this->issue, array_values(array_filter($this->pullRequests, $matches)), $this->bitbucket);
    }

    public function getIssue(): JiraIssue
    {
        return $this->issue;
    }

    public function getIssueKey(): string
    {
        return $this->issue->key;
    }

    /**
     * @return PullRequest[]
     */
    public function getPullRequests(): array
    {
        return $this->pullRequests;
    }

    public function count(): int
    {
        return count($this->pullRequests);
    }

    public function getTitle(): string
    {
        return $this->issue->summary ?? $this->issue->key;
    }

    public function getUrl(): string
    {
        return $this->issue->getUrl();
    }

    /**
     * When the issue or one of its pull requests was last updated.
     */
    public function getUpdatedOn(): ?Carbon
    {
        return collect($this->pullRequests)
            ->map(fn(PullRequest $pullRequest) => Carbon::parse($pullRequest->getData()['updated_on']))
            ->push($this->issue->issue_updated_on)
            ->filter()
            ->max();
    }

    /**
     * Combined diff size of the group's pull requests, or null while any of them hasn't been synced yet or when there are none.
     *
     * @return array{files: int, lines_added: int, lines_removed: int, lines: int}|null
     */
    public function getDiffSize(): ?array
    {
        if ($this->pullRequests === []) {
            return null;
        }

        $total = ['files' => 0, 'lines_added' => 0, 'lines_removed' => 0];
        foreach ($this->pullRequests as $pullRequest) {
            $size = $pullRequest->getDiffSize();
            if ($size === null) {
                return null;
            }
            foreach ($total as $key => $value) {
                $total[$key] = $value + $size[$key];
            }
        }
        $total['lines'] = $total['lines_added'] + $total['lines_removed'];

        return $total;
    }

    public function getAuthors(): array
    {
        return self::uniqueUsers(array_map(fn(PullRequest $pullRequest) => $pullRequest->getData()['author'], $this->pullRequests));
    }

    /**
     * Those the pull requests are waiting on; without pull requests, the issue's assignee.
     */
    public function getAssignees(): array
    {
        if ($this->pullRequests === []) {
            return isset($this->issue->assignee['accountId']) ? [$this->bitbucket->getJiraUser($this->issue->assignee)] : [];
        }

        return self::uniqueUsers(array_merge(...array_map(fn(PullRequest $pullRequest) => $pullRequest->getAssignees(), $this->pullRequests)));
    }

    /**
     * @param string[] $uuids user UUIDs
     */
    public function isAssignedTo(array $uuids): bool
    {
        return array_any($this->getAssignees(), fn(array $assignee) => in_array($assignee['uuid'], $uuids, true));
    }

    protected static function uniqueUsers(array $users): array
    {
        $unique = [];
        foreach ($users as $user) {
            $unique[$user['account_id'] ?? $user['uuid'] ?? $user['nickname']] = $user;
        }

        return array_values($unique);
    }
}
