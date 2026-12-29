<?php

namespace App\Http\Controllers;

use App\Models\JiraIssue;
use App\Services\Bitbucket;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class DevelopController extends Controller
{
    /** Assignee filter value for everyone's tickets; without the filter the user sees their own. */
    public const EVERYONE = 'all';

    /** Assignee filter value for tickets without an assignee. */
    public const UNASSIGNED = 'none';

    public function index(Request $request, Bitbucket $bitbucket): View
    {
        $tickets = JiraIssue::where('is_finished', false)->orderByDesc('issue_updated_on')->get()
            ->reject(fn(JiraIssue $ticket) => $ticket->isInReview())
            // Only the Jira projects that the user's Atlassian account may browse.
            ->filter($request->user()->access()->canSeeIssue(...));

        // Bitbucket and Jira share the Atlassian account ID.
        $member = $bitbucket->getAllUsers()['{' . $request->user()->uuid . '}'] ?? null;
        $me = $member['account_id'] ?? null;

        $projectLabels = JiraIssue::projectLabels($tickets);

        // Like on the Reviews page, the assignee counters count everything, the projects count within the selected
        // assignees and the statuses within both.
        $assignees = self::assignees($tickets, $me, $member);
        $selectedAssignees = self::selectedAssignees($request->string('assignee')->toString(), $assignees, $me);
        if ($selectedAssignees !== []) {
            $tickets = $tickets->filter(fn(JiraIssue $ticket) => in_array(self::assigneeId($ticket), $selectedAssignees, true));
        }

        $projectCounts = $tickets->countBy(fn(JiraIssue $ticket) => $ticket->projectKey());
        // Projects without tickets go last; the rest of the order stays.
        uksort($projectLabels, fn($a, $b) => $projectCounts->has($b) <=> $projectCounts->has($a));
        $project = $request->string('project')->toString();
        $project = array_key_exists($project, $projectLabels) ? $project : null;
        if ($project !== null) {
            $tickets = $tickets->filter(fn(JiraIssue $ticket) => $ticket->projectKey() === $project);
        }

        $selectedStatuses = array_values(array_unique(array_map(
            mb_strtolower(...),
            array_filter((array) $request->query('status'), is_string(...)),
        )));
        $statuses = self::statuses($tickets, $selectedStatuses);
        if ($selectedStatuses !== []) {
            $tickets = $tickets->filter(fn(JiraIssue $ticket) => in_array($ticket->statusKey(), $selectedStatuses, true));
        }

        return view('develop.index', [
            'tickets' => $tickets,
            'assignees' => $assignees,
            'selectedAssignees' => $selectedAssignees,
            'projects' => $projectLabels,
            'projectCounts' => $projectCounts,
            'project' => $project,
            'statuses' => $statuses,
            'selectedStatuses' => $selectedStatuses,
            'me' => $me,
        ]);
    }

    protected static function assigneeId(JiraIssue $ticket): string
    {
        return $ticket->assignee['accountId'] ?? self::UNASSIGNED;
    }

    /**
     * Everyone with tickets: the user first (even without any), then by name, and "Unassigned" last.
     *
     * @param Collection<int, JiraIssue> $tickets
     * @param array|null $member the user as a Bitbucket member
     * @return array<string, array{name: string, avatar: ?string, count: int}> by assignee id
     */
    protected static function assignees(Collection $tickets, ?string $me, ?array $member): array
    {
        $assignees = [];
        if ($me !== null) {
            $assignees[$me] = [
                'name' => $member['display_name'] ?? $member['nickname'] ?? '',
                'avatar' => $member['links']['avatar']['href'] ?? null,
                'count' => 0,
            ];
        }
        foreach ($tickets as $ticket) {
            $id = self::assigneeId($ticket);
            $assignees[$id] ??= [
                'name' => $id === self::UNASSIGNED ? 'Unassigned' : $ticket->assignee['displayName'] ?? $id,
                'avatar' => $ticket->assignee['avatarUrls']['48x48'] ?? null,
                'count' => 0,
            ];
            $assignees[$id]['count']++;
        }

        $rank = fn(string $id) => match ($id) {
            $me => 0,
            self::UNASSIGNED => 2,
            default => 1,
        };
        uksort($assignees, fn($a, $b) => $rank($a) <=> $rank($b) ?: strnatcasecmp($assignees[$a]['name'], $assignees[$b]['name']));

        return $assignees;
    }

    /**
     * @param array<string, array> $assignees by assignee id
     * @return string[] assignee ids; empty for everyone
     */
    protected static function selectedAssignees(string $filter, array $assignees, ?string $me): array
    {
        if ($filter === self::EVERYONE) {
            return [];
        }

        $selected = array_values(array_filter(explode(',', $filter), fn($id) => array_key_exists($id, $assignees)));

        return $selected === [] && $me !== null ? [$me] : $selected;
    }

    /**
     * Statuses of the tickets, by name. Selected ones stay, so that they can be deselected.
     *
     * @param Collection<int, JiraIssue> $tickets
     * @param string[] $selected status keys
     * @return array<string, array{name: string, count: int}> by status key
     */
    protected static function statuses(Collection $tickets, array $selected): array
    {
        $statuses = [];
        foreach ($tickets as $ticket) {
            $statuses[$ticket->statusKey()] ??= ['name' => $ticket->status, 'count' => 0];
            $statuses[$ticket->statusKey()]['count']++;
        }
        foreach ($selected as $key) {
            $statuses[$key] ??= ['name' => mb_convert_case($key, MB_CASE_TITLE), 'count' => 0];
        }
        ksort($statuses, SORT_NATURAL);

        return $statuses;
    }
}
