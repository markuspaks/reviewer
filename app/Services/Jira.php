<?php

namespace App\Services;

use App\Models\JiraIssue;
use App\Models\Setting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class Jira
{
    /**
     * Setting: Jira site per Bitbucket workspace, as JSON {"workspace": "https://site.atlassian.net"}.
     * Workspaces not listed use JIRA_URL. One Atlassian API token works on every site its account can open.
     */
    public const SITES = 'jira_sites';

    /**
     * Setting: prefixes of the projects to sync per Jira site, as JSON {"https://site.atlassian.net": ["ABC"]}.
     * Every project of a site that isn't listed is synced.
     */
    public const PROJECTS = 'jira_projects';

    /**
     * Matches Jira issue keys such as ABC-123.
     */
    public const ISSUE_KEY_PATTERN = '/(?<![A-Za-z0-9])([A-Z][A-Z0-9_]+-[1-9][0-9]*)(?![A-Za-z0-9])/';

    /** Issue fields the sync stores (see JiraSync). */
    protected const SYNCED_FIELDS = ['summary', 'status', 'issuetype', 'priority', 'assignee', 'updated'];

    /**
     * Issues read in this request, per site and key; null means "not synced".
     *
     * @var array<string, JiraIssue|null>
     */
    protected array $issues = [];

    public function isConfigured(): bool
    {
        return config('services.jira.url')
            && config('services.jira.email')
            && config('services.jira.api_token');
    }

    /**
     * Jira sites set per workspace on the Configuration page.
     *
     * @return array<string, string> workspace => site URL
     */
    public function workspaceSites(): array
    {
        return json_decode(Setting::getValue(self::SITES) ?? '[]', true) ?: [];
    }

    /**
     * The Jira site for a Bitbucket workspace: its own one, or JIRA_URL.
     */
    public function siteUrl(?string $workspace = null): ?string
    {
        $url = ($workspace !== null ? $this->workspaceSites()[$workspace] ?? null : null) ?? config('services.jira.url');

        return $url ? rtrim($url, '/') : null;
    }

    /**
     * Every Jira site in use: JIRA_URL first, then the workspaces' own ones.
     *
     * @return string[]
     */
    public function siteUrls(): array
    {
        return array_values(array_unique(array_filter([$this->siteUrl(), ...array_map(fn($url) => rtrim($url, '/'), $this->workspaceSites())])));
    }

    /**
     * Prefixes of the projects to sync, per site that is limited to some.
     *
     * @return array<string, string[]> site URL => project prefixes
     */
    public function siteProjects(): array
    {
        return json_decode(Setting::getValue(self::PROJECTS) ?? '[]', true) ?: [];
    }

    public function isSynced(string $siteUrl, string $issueKey): bool
    {
        $projects = $this->siteProjects()[$siteUrl] ?? [];

        return $projects === [] || in_array(strstr($issueKey, '-', true), $projects, true);
    }

    /**
     * The Jira site that a link in the text points to, or null when there is no link to a site in use.
     */
    public function findSiteUrl(string $text): ?string
    {
        return array_find($this->siteUrls(), fn(string $site) => stripos($text, "$site/") !== false);
    }

    /**
     * First Jira issue key found in the given texts, checked in order.
     */
    public static function findIssueKey(?string ...$texts): ?string
    {
        foreach ($texts as $text) {
            if ($text !== null && preg_match(self::ISSUE_KEY_PATTERN, $text, $matches)) {
                return $matches[1];
            }
        }

        return null;
    }

    /**
     * The Jira assignee of the issue (accountId, displayName, avatarUrls, ...), or null.
     */
    public function getIssueAssignee(string $issueKey, ?string $workspace = null): ?array
    {
        return $this->getIssue($issueKey, $workspace)?->assignee;
    }

    public function getIssueSummary(string $issueKey, ?string $workspace = null): ?string
    {
        return $this->getIssue($issueKey, $workspace)?->summary;
    }

    /**
     * Link to the issue in Jira (on the workspace's site), or null when no site is set.
     */
    public function getIssueUrl(string $issueKey, ?string $workspace = null): ?string
    {
        $url = $this->siteUrl($workspace);

        return $url ? $url . '/browse/' . rawurlencode($issueKey) : null;
    }

    /**
     * Full issue from Jira, live: summary, status, type, priority, people, labels, description and comments
     * (rich text in Atlassian Document Format) and the list of attachments. Null when the issue doesn't exist or
     * isn't visible.
     *
     * @throws \Illuminate\Http\Client\RequestException for other failures
     */
    public function fetchIssueDetails(string $issueKey, ?string $siteUrl = null): ?array
    {
        $response = $this->client(Http::createPendingRequest(), $siteUrl)
            ->timeout(30)
            ->get('/rest/api/3/issue/' . rawurlencode($issueKey), [
                'fields' => 'summary,status,issuetype,priority,assignee,reporter,labels,components,fixVersions,parent,'
                    . 'subtasks,issuelinks,created,updated,description,comment,attachment',
            ]);

        if ($response->notFound()) {
            return null;
        }

        $issue = $response->throw()->json();
        // Jira puts only the latest comments in the issue (up to its own limit); the rest are read page by page.
        $comment = $issue['fields']['comment'] ?? [];
        if (($comment['total'] ?? 0) > count($comment['comments'] ?? [])) {
            $issue['fields']['comment']['comments'] = $this->fetchComments($issueKey, $siteUrl);
        }

        return $issue;
    }

    /**
     * Every comment of the issue, oldest first, read 100 at a time.
     *
     * @throws \Illuminate\Http\Client\RequestException
     */
    protected function fetchComments(string $issueKey, ?string $siteUrl): array
    {
        $comments = [];
        do {
            $response = $this->client(Http::createPendingRequest(), $siteUrl)
                ->timeout(30)
                ->get('/rest/api/3/issue/' . rawurlencode($issueKey) . '/comment', [
                    'startAt' => count($comments),
                    'maxResults' => 100,
                    'orderBy' => 'created',
                ])
                ->throw();
            $page = $response->json('comments') ?? [];
            $comments = [...$comments, ...$page];
        } while ($page !== [] && count($comments) < (int) $response->json('total'));

        return $comments;
    }

    /**
     * Adds a comment to the issue, as the Jira account of Reviewer. In a service project an internal comment is hidden
     * from the customer and a public one is shown to them; other projects have no such difference.
     *
     * @param array $body the comment in Atlassian Document Format
     * @return array|null the comment (id, ...), or null when the issue doesn't exist or isn't visible
     * @throws \Illuminate\Http\Client\RequestException for other failures
     */
    public function addComment(string $issueKey, array $body, bool $internal, ?string $siteUrl = null): ?array
    {
        $response = $this->client(Http::createPendingRequest(), $siteUrl)
            ->timeout(30)
            ->post('/rest/api/3/issue/' . rawurlencode($issueKey) . '/comment', [
                'body' => $body,
                'properties' => [['key' => 'sd.public.comment', 'value' => ['internal' => $internal]]],
            ]);

        if ($response->notFound()) {
            return null;
        }

        return $response->throw()->json();
    }

    /**
     * The file of an issue attachment, or null when it can't be downloaded.
     */
    public function fetchAttachment(string $attachmentId, ?string $siteUrl = null): ?string
    {
        try {
            $response = $this->client(Http::createPendingRequest(), $siteUrl)
                ->timeout(30)
                ->accept('*/*')
                ->get('/rest/api/3/attachment/content/' . rawurlencode($attachmentId));
        } catch (ConnectionException $e) {
            Log::warning("Could not download Jira attachment $attachmentId: " . $e->getMessage());
            return null;
        }

        if (!$response->successful()) {
            Log::warning("Could not download Jira attachment $attachmentId: HTTP " . $response->status());
            return null;
        }

        return $response->body();
    }

    /**
     * The issue on the workspace's Jira site, from the local copy made by the sync.
     */
    protected function getIssue(string $issueKey, ?string $workspace): ?JiraIssue
    {
        $site = $this->siteUrl($workspace);
        $id = "$site $issueKey";
        if (!array_key_exists($id, $this->issues)) {
            $this->issues[$id] = JiraIssue::where('site', $site)->where('key', $issueKey)->first();
        }

        return $this->issues[$id];
    }

    /**
     * Keys and fields of the given issues that changed in the last $minutes minutes (one search per 100 issues).
     * Used by the quick sync. Returns null when the search fails, so the caller can fetch everything instead.
     *
     * @param string[] $issueKeys issues that exist (already synced)
     * @return array<string, array>|null fields per changed issue key
     */
    public function fetchIssuesUpdatedWithin(array $issueKeys, int $minutes, ?string $siteUrl = null): ?array
    {
        $fields = [];
        foreach (array_chunk($issueKeys, 100) as $chunk) {
            // A relative date avoids timezone differences between this server and the Jira user's profile.
            $jql = 'issuekey in (' . implode(',', $chunk) . ") AND updated >= \"-{$minutes}m\"";
            $nextPageToken = null;
            do {
                $response = $this->client(Http::createPendingRequest(), $siteUrl)
                    ->timeout(30)
                    ->post('/rest/api/3/search/jql', array_filter([
                        'jql' => $jql,
                        'fields' => self::SYNCED_FIELDS,
                        'maxResults' => 100,
                        'nextPageToken' => $nextPageToken,
                    ]));

                if (!$response->successful()) {
                    Log::warning('Jira search for updated issues failed (HTTP ' . $response->status() . '), fetching all issues instead.');
                    return null;
                }

                foreach ($response->json('issues') ?? [] as $issue) {
                    $fields[$issue['key']] = $issue['fields'] ?? [];
                }
                $nextPageToken = $response->json('nextPageToken');
            } while ($nextPageToken);
        }

        return $fields;
    }

    /**
     * Fetch the issues from Jira, 10 requests at a time. Used by the sync.
     *
     * @param string[] $issueKeys
     * @return array<string, array|null> fields per issue key; null when not found or failed
     */
    public function fetchIssues(array $issueKeys, ?string $siteUrl = null): array
    {
        $fields = [];
        foreach (array_chunk($issueKeys, 10) as $chunk) {
            $responses = Http::pool(fn(Pool $pool) => array_map(
                fn(string $issueKey) => $this->client($pool->as($issueKey), $siteUrl)
                    ->timeout(15)
                    ->get('/rest/api/3/issue/' . rawurlencode($issueKey), ['fields' => implode(',', self::SYNCED_FIELDS)]),
                $chunk
            ));

            foreach ($chunk as $issueKey) {
                $response = $responses[$issueKey];
                if ($response instanceof Response && $response->successful()) {
                    $fields[$issueKey] = $response->json('fields');
                    continue;
                }

                $fields[$issueKey] = null;
                if (!($response instanceof Response && $response->notFound())) {
                    $error = $response instanceof Response ? 'HTTP ' . $response->status() : $response->getMessage();
                    Log::warning("Could not fetch Jira issue $issueKey: $error");
                }
            }
        }

        return $fields;
    }

    /**
     * Every project of the site that the Jira login can see, by name; null when the site can't be read.
     *
     * @return array<string, string>|null project names per prefix
     */
    public function fetchProjects(string $siteUrl): ?array
    {
        $projects = [];
        do {
            try {
                $response = $this->client(Http::createPendingRequest(), $siteUrl)
                    ->timeout(10)
                    ->get('/rest/api/3/project/search', ['orderBy' => 'name', 'maxResults' => 50, 'startAt' => count($projects)]);
            } catch (ConnectionException $e) {
                Log::warning("Could not fetch the projects of $siteUrl: " . $e->getMessage());
                return null;
            }

            if (!$response->successful()) {
                Log::warning("Could not fetch the projects of $siteUrl: HTTP " . $response->status());
                return null;
            }

            $page = array_column($response->json('values') ?? [], 'name', 'key');
            $projects += $page;
        } while ($page !== [] && $response->json('isLast') === false);

        return $projects;
    }

    /**
     * Atlassian account IDs (shared by Jira and Bitbucket) of the people with this email, over every site. Jira finds
     * a user by their full email also when it hides the address, so a single person found without one counts too.
     *
     * @return string[] empty when nobody is found, or Jira doesn't let the login search users
     */
    public function findAccountIdsByEmail(string $email): array
    {
        if (!$this->isConfigured()) {
            return [];
        }

        $accountIds = [];
        foreach ($this->siteUrls() as $siteUrl) {
            try {
                $response = $this->client(Http::createPendingRequest(), $siteUrl)
                    ->timeout(10)
                    ->get('/rest/api/3/user/search', ['query' => $email, 'maxResults' => 50]);
            } catch (ConnectionException $e) {
                Log::warning("Could not search the users of $siteUrl: " . $e->getMessage());
                continue;
            }

            if (!$response->successful()) {
                Log::warning("Could not search the users of $siteUrl: HTTP " . $response->status());
                continue;
            }

            $people = array_values(array_filter(
                $response->json() ?? [],
                fn($user) => is_array($user) && ($user['accountType'] ?? 'atlassian') === 'atlassian' && !empty($user['accountId']),
            ));
            $withEmail = array_filter($people, fn(array $user) => strcasecmp($user['emailAddress'] ?? '', $email) === 0);
            $hidden = array_filter($people, fn(array $user) => empty($user['emailAddress']));
            $found = $withEmail ?: (count($hidden) === 1 ? $hidden : []);

            array_push($accountIds, ...array_column($found, 'accountId'));
        }

        return array_values(array_unique($accountIds));
    }

    /**
     * Atlassian account IDs of everyone with the Browse projects permission in the project; null when Jira can't be
     * read or doesn't let the login search users.
     *
     * @return string[]|null
     */
    public function fetchProjectBrowsers(string $siteUrl, string $project): ?array
    {
        $accountIds = [];
        $startAt = 0;
        // Until an empty page: Jira may return fewer users than asked for before the last one.
        do {
            $users = $this->usersWithBrowsePermission($siteUrl, $project, ['query' => '', 'startAt' => $startAt, 'maxResults' => 100]);
            if ($users === null) {
                return null;
            }
            array_push($accountIds, ...array_column($users, 'accountId'));
            $startAt += 100;
        } while ($users !== []);

        return array_values(array_unique($accountIds));
    }

    /**
     * Whether the person may browse the project, asked from Jira now; null when Jira can't be read.
     */
    public function canBrowseProject(string $siteUrl, string $project, string $accountId): ?bool
    {
        $users = $this->usersWithBrowsePermission($siteUrl, $project, ['accountId' => $accountId]);

        return $users === null ? null : in_array($accountId, array_column($users, 'accountId'), true);
    }

    /**
     * @return array[]|null Jira users; none when the site has no such project
     */
    protected function usersWithBrowsePermission(string $siteUrl, string $project, array $query): ?array
    {
        try {
            $response = $this->client(Http::createPendingRequest(), $siteUrl)
                ->timeout(10)
                ->get('/rest/api/3/user/permission/search', $query + ['permissions' => 'BROWSE_PROJECTS', 'projectKey' => $project]);
        } catch (ConnectionException $e) {
            Log::warning("Could not read who may browse $project on $siteUrl: " . $e->getMessage());
            return null;
        }

        if ($response->status() === 404) {
            return [];
        }
        if (!$response->successful()) {
            Log::warning("Could not read who may browse $project on $siteUrl: HTTP " . $response->status());
            return null;
        }

        return array_values(array_filter($response->json() ?? [], is_array(...)));
    }

    /**
     * Every issue of the site's synced projects that isn't done, 100 per request.
     *
     * @return array<string, array>|null fields per issue key; null when the site can't be read
     */
    public function fetchUnfinishedIssues(string $siteUrl): ?array
    {
        $jql = 'statusCategory != Done ORDER BY created DESC';
        if ($projects = $this->siteProjects()[$siteUrl] ?? []) {
            // Jira refuses the whole search when one of the projects doesn't exist (any more).
            $available = $this->fetchProjects($siteUrl);
            if ($available === null) {
                return null;
            }
            $projects = array_intersect($projects, array_keys($available));
            if ($projects === []) {
                return [];
            }
            $jql = 'project in ("' . implode('", "', $projects) . "\") AND $jql";
        }

        $fields = [];
        $nextPageToken = null;
        do {
            try {
                $response = $this->client(Http::createPendingRequest(), $siteUrl)
                    ->timeout(30)
                    ->post('/rest/api/3/search/jql', array_filter([
                        'jql' => $jql,
                        'fields' => self::SYNCED_FIELDS,
                        'maxResults' => 100,
                        'nextPageToken' => $nextPageToken,
                    ]));
            } catch (ConnectionException $e) {
                Log::warning("Could not fetch the unfinished issues of $siteUrl: " . $e->getMessage());
                return null;
            }

            if (!$response->successful()) {
                Log::warning("Could not fetch the unfinished issues of $siteUrl: HTTP " . $response->status());
                return null;
            }

            foreach ($response->json('issues') ?? [] as $issue) {
                $fields[$issue['key']] = $issue['fields'] ?? [];
            }
            $nextPageToken = $response->json('nextPageToken');
        } while ($nextPageToken);

        return $fields;
    }

    protected function client(PendingRequest $request, ?string $siteUrl): PendingRequest
    {
        return $request->baseUrl(rtrim($siteUrl ?? (string) config('services.jira.url'), '/'))
            ->withBasicAuth((string) config('services.jira.email'), (string) config('services.jira.api_token'))
            ->acceptJson();
    }
}
