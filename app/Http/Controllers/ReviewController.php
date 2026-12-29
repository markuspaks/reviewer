<?php

namespace App\Http\Controllers;

use App\Auth\Home;
use App\Auth\Permission;
use App\Models\JiraIssue;
use App\Models\PullRequest;
use App\Models\PullRequestGroup;
use App\Services\Bitbucket;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ReviewController extends Controller
{
    /** Sort options of the list, the first being the default. */
    public const SORTS = [
        'updated' => 'Recently updated',
        'files-asc' => 'Fewest files',
        'files-desc' => 'Most files',
        'lines-asc' => 'Fewest lines',
        'lines-desc' => 'Most lines',
    ];

    public function index(Request $request, Bitbucket $bitbucket): View|RedirectResponse
    {
        if (!$request->user()->can(Permission::PULL_REQUESTS_LIST)) {
            return redirect()->to(Home::url($request->user()));
        }

        // Only what the user's Atlassian account has access to: their Jira projects, workspaces and fellow members.
        $access = $request->user()->access();
        $allGroups = $access->visibleGroups($bitbucket->getTicketsInReview());

        // The reviewer counters come first and count all tickets in review: the filters below count within the
        // selected reviewers.
        $users = $bitbucket->getUsersWithTicketsInReview(array_filter($bitbucket->getAllUsers(), $access->sharesWorkspaceWith(...)), $allGroups);
        foreach ($users as $uuid => $user) {
            $users[$uuid]['pull_requests'] = self::countPullRequests($user['tickets']);
            $users[$uuid]['tickets'] = count($user['tickets']);
        }

        $reviewers = array_values(array_filter(
            explode(',', (string) $request->query('reviewer')),
            fn($uuid) => array_key_exists($uuid, $users),
        ));
        $groups = $reviewers === [] ? $allGroups : array_values(array_filter(
            $allGroups,
            fn(PullRequestGroup $group) => $group->isAssignedTo($reviewers),
        ));

        $projects = [];
        foreach (JiraIssue::projectLabels(array_map(fn(PullRequestGroup $group) => $group->getIssue(), $allGroups)) as $key => $label) {
            $inProject = array_filter($groups, fn(PullRequestGroup $group) => $group->getIssue()->projectKey() === $key);
            $projects[$key] = ['label' => $label, 'tickets' => count($inProject), 'pull_requests' => self::countPullRequests($inProject)];
        }
        // Projects without tickets go last; the rest of the order stays.
        uasort($projects, fn($a, $b) => ($b['tickets'] > 0) <=> ($a['tickets'] > 0));
        $project = array_key_exists((string) $request->query('project'), $projects) ? $request->query('project') : null;
        if ($project !== null) {
            $isInProject = fn(PullRequestGroup $group) => $group->getIssue()->projectKey() === $project;
            $allGroups = array_values(array_filter($allGroups, $isInProject));
            $groups = array_values(array_filter($groups, $isInProject));
        }

        // The other filters are about pull requests, so tickets without any show only while none is chosen.
        $workspaces = self::countBy($allGroups, $groups, fn(PullRequest $pullRequest) => $pullRequest->getWorkspace());
        $repositories = self::countBy($allGroups, $groups, fn(PullRequest $pullRequest) => $pullRequest->getRepository());
        ksort($workspaces, SORT_NATURAL | SORT_FLAG_CASE);
        ksort($repositories, SORT_NATURAL | SORT_FLAG_CASE);

        $workspace = array_key_exists((string) $request->query('workspace'), $workspaces) ? $request->query('workspace') : null;
        $repository = array_key_exists((string) $request->query('repository'), $repositories) ? $request->query('repository') : null;
        if ($workspace !== null && $repository !== null && !str_starts_with($repository, "$workspace/")) {
            $repository = null;
        }
        if ($workspace !== null) {
            $repositories = array_filter($repositories, fn($name) => str_starts_with($name, "$workspace/"), ARRAY_FILTER_USE_KEY);
        }

        if ($workspace !== null || $repository !== null) {
            $inWorkspaceAndRepository = fn(PullRequest $pullRequest) =>
                ($workspace === null || $pullRequest->getWorkspace() === $workspace)
                && ($repository === null || $pullRequest->getRepository() === $repository);
            $allGroups = self::withPullRequests($allGroups, $inWorkspaceAndRepository);
            $groups = self::withPullRequests($groups, $inWorkspaceAndRepository);
        }

        $authorUsers = [];
        foreach ($allGroups as $group) {
            foreach ($group->getPullRequests() as $pullRequest) {
                $authorUsers[$pullRequest->getAuthor()['uuid']] = $pullRequest->getAuthor();
            }
        }
        $authors = self::countBy($allGroups, $groups, fn(PullRequest $pullRequest) => $pullRequest->getAuthor()['uuid']);
        foreach ($authors as $uuid => $counts) {
            $authors[$uuid]['user'] = $authorUsers[$uuid];
        }
        uasort($authors, fn($a, $b) => strnatcasecmp(self::userName($a['user']), self::userName($b['user'])));

        $author = array_key_exists((string) $request->query('author'), $authors) ? $request->query('author') : null;
        if ($author !== null) {
            $groups = self::withPullRequests($groups, fn(PullRequest $pullRequest) => $pullRequest->getAuthor()['uuid'] === $author);
        }

        $sort = array_key_exists((string) $request->query('sort'), self::SORTS) ? $request->query('sort') : array_key_first(self::SORTS);

        return view('reviews.index', [
            'users' => $users,
            'groups' => self::sortGroups($groups, $sort),
            'pullRequestCount' => self::countPullRequests($groups),
            'projects' => $projects,
            'workspaces' => $workspaces,
            'repositories' => $repositories,
            'authors' => $authors,
            'sorts' => self::SORTS,
            'sort' => $sort,
            // Kept on every link of the page; the default sort stays out of the URL.
            'filters' => array_filter([
                'project' => $project,
                'workspace' => $workspace,
                'repository' => $repository,
                'author' => $author,
                'sort' => $sort === array_key_first(self::SORTS) ? null : $sort,
            ]),
            'reviewers' => $reviewers,
        ]);
    }

    /**
     * The groups with only their matching pull requests, without the groups that have none.
     *
     * @param PullRequestGroup[] $groups
     * @param callable(PullRequest): bool $matches
     * @return PullRequestGroup[]
     */
    protected static function withPullRequests(array $groups, callable $matches): array
    {
        return array_values(array_filter(
            array_map(fn(PullRequestGroup $group) => $group->filter($matches), $groups),
            fn(PullRequestGroup $group) => $group->count() > 0,
        ));
    }

    /**
     * @param PullRequestGroup[] $groups
     */
    protected static function countPullRequests(array $groups): int
    {
        return array_sum(array_map(fn(PullRequestGroup $group) => $group->count(), $groups));
    }

    /**
     * Tickets and pull requests per key. Every key of $allGroups is present, with zeros when $groups has none of it.
     *
     * @param PullRequestGroup[] $allGroups
     * @param PullRequestGroup[] $groups
     * @param callable(PullRequest): string $keyOf
     * @return array<string, array{tickets: int, pull_requests: int}>
     */
    protected static function countBy(array $allGroups, array $groups, callable $keyOf): array
    {
        $counts = [];
        foreach ($allGroups as $group) {
            foreach ($group->getPullRequests() as $pullRequest) {
                $counts[$keyOf($pullRequest)] = ['tickets' => 0, 'pull_requests' => 0];
            }
        }
        foreach ($groups as $group) {
            foreach (array_count_values(array_map($keyOf, $group->getPullRequests())) as $key => $pullRequestCount) {
                $counts[$key]['tickets']++;
                $counts[$key]['pull_requests'] += $pullRequestCount;
            }
        }

        return $counts;
    }

    /**
     * Groups come most recently updated first. By size, groups without pull requests or whose size isn't synced yet go last;
     * equal sizes keep the most recently updated first (usort is stable).
     *
     * @param PullRequestGroup[] $groups
     * @return PullRequestGroup[]
     */
    protected static function sortGroups(array $groups, string $sort): array
    {
        if ($sort === 'updated') {
            return $groups;
        }

        [$field, $direction] = explode('-', $sort);
        usort($groups, function (PullRequestGroup $a, PullRequestGroup $b) use ($field, $direction) {
            $sizeA = $a->getDiffSize()[$field] ?? null;
            $sizeB = $b->getDiffSize()[$field] ?? null;
            if ($sizeA === null || $sizeB === null) {
                return ($sizeA === null) <=> ($sizeB === null);
            }

            return $direction === 'asc' ? $sizeA <=> $sizeB : $sizeB <=> $sizeA;
        });

        return $groups;
    }

    protected static function userName(array $user): string
    {
        return $user['display_name'] ?? $user['nickname'] ?? '';
    }
}
