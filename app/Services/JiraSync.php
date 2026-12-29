<?php

namespace App\Services;

use App\Models\JiraIssue;
use App\Models\JiraProject;
use Illuminate\Support\Carbon;

/**
 * Copies Jira issues into the local database: the unfinished ones of every site (for the Develop page) and those that
 * open pull requests refer to, finished or not. Sites can be limited to some projects (Jira::PROJECTS). Part of the sync
 * (see Sync).
 */
class JiraSync
{
    public function __construct(protected Jira $jira)
    {
    }

    /**
     * Read the issues from Jira, without writing anything.
     *
     * @param array<string, string[]> $referencedKeys issue keys of open pull requests, per site
     * @param int|null $updatedWithin re-read referenced issues that are already stored only when they changed in this
     *                                many minutes; null re-reads all of them
     * @return array<string, array{issues: array<string, array>, complete: bool}> fields per issue key, per site;
     *         complete is false when the site's unfinished issues couldn't be read
     */
    public function fetch(array $referencedKeys, ?int $updatedWithin): array
    {
        if (!$this->jira->isConfigured()) {
            return [];
        }

        $referencedKeys = $this->synced($referencedKeys);
        $sites = [];
        foreach ($this->jira->siteUrls() as $site) {
            $unfinished = $this->jira->fetchUnfinishedIssues($site);
            $otherKeys = array_values(array_diff($referencedKeys[$site] ?? [], array_keys($unfinished ?? [])));
            $sites[$site] = [
                'issues' => ($unfinished ?? []) + $this->fetchReferenced($site, $otherKeys, $updatedWithin, $unfinished !== null),
                'complete' => $unfinished !== null,
            ];
        }

        return $sites;
    }

    /**
     * Write the fetched issues and remove those that are finished (or gone) and not referenced. A site whose unfinished
     * issues couldn't be read keeps what it has.
     *
     * @param array<string, array{issues: array<string, array>, complete: bool}> $sites from fetch()
     * @param array<string, string[]> $referencedKeys issue keys of open pull requests, per site
     */
    public function save(array $sites, array $referencedKeys): void
    {
        if ($sites === []) {
            return;
        }

        $referencedKeys = $this->synced($referencedKeys);
        foreach ($sites as $site => $fetched) {
            foreach ($fetched['issues'] as $key => $fields) {
                JiraIssue::updateOrCreate(['site' => $site, 'key' => $key], [
                    'summary' => $fields['summary'] ?? null,
                    'status' => $fields['status']['name'] ?? '',
                    'is_finished' => ($fields['status']['statusCategory']['key'] ?? null) === 'done',
                    'type' => $fields['issuetype']['name'] ?? null,
                    'priority' => $fields['priority']['name'] ?? null,
                    'assignee' => $fields['assignee'] ?? null,
                    'issue_updated_on' => isset($fields['updated'])
                        ? Carbon::parse($fields['updated'])->setTimezone(config('app.timezone'))
                        : null,
                ]);
            }
            if ($fetched['complete']) {
                JiraIssue::where('site', $site)
                    ->whereNotIn('key', [...array_keys($fetched['issues']), ...$referencedKeys[$site] ?? []])
                    ->delete();
            }
        }
        JiraIssue::whereNotIn('site', array_keys($sites))->delete();
    }

    /**
     * Who may browse each project that has synced issues, read from Jira without writing anything. Every project on a
     * full sync, otherwise only the projects that are new here.
     *
     * @param array<string, array{issues: array<string, array>, complete: bool}> $sites from fetch()
     * @return array<string, array<string, string[]>> account IDs per project prefix, per site; a project that couldn't
     *         be read is left out
     */
    public function fetchAccess(array $sites, bool $full): array
    {
        $access = [];
        foreach ($sites as $site => $fetched) {
            $known = $full ? [] : JiraProject::where('site', $site)->pluck('key')->all();
            foreach (array_diff(self::projectsOf($site, $fetched), $known) as $project) {
                $accountIds = $this->jira->fetchProjectBrowsers($site, $project);
                if ($accountIds !== null) {
                    $access[$site][$project] = $accountIds;
                }
            }
        }

        return $access;
    }

    /**
     * Write who may browse the projects and remove the projects that have no issues left. A project that couldn't be
     * read keeps who it had.
     *
     * @param array<string, array{issues: array<string, array>, complete: bool}> $sites from fetch()
     * @param array<string, array<string, string[]>> $access from fetchAccess()
     */
    public function saveAccess(array $sites, array $access): void
    {
        if ($sites === []) {
            return;
        }

        foreach ($access as $site => $projects) {
            foreach ($projects as $project => $accountIds) {
                JiraProject::updateOrCreate(['site' => $site, 'key' => $project], ['account_ids' => $accountIds]);
            }
        }
        foreach ($sites as $site => $fetched) {
            JiraProject::where('site', $site)->whereNotIn('key', self::projectsOf($site, $fetched))->delete();
        }
        JiraProject::whereNotIn('site', array_keys($sites))->delete();
    }

    /**
     * Prefixes of the projects with issues on the site: the fetched ones and those already stored.
     *
     * @param array{issues: array<string, array>, complete: bool} $fetched
     * @return string[]
     */
    protected static function projectsOf(string $site, array $fetched): array
    {
        $keys = [...array_keys($fetched['issues']), ...JiraIssue::where('site', $site)->pluck('key')->all()];

        return array_values(array_unique(array_map(fn(string $key) => strstr($key, '-', true), $keys)));
    }

    /**
     * Without the keys of projects that aren't synced.
     *
     * @param array<string, string[]> $keys issue keys per site
     * @return array<string, string[]>
     */
    protected function synced(array $keys): array
    {
        foreach ($keys as $site => $siteKeys) {
            $keys[$site] = array_values(array_filter($siteKeys, fn(string $key) => $this->jira->isSynced($site, $key)));
        }

        return $keys;
    }

    /**
     * @param string[] $keys
     * @param bool $areFinished whether the keys are known not to be among the site's unfinished issues
     * @return array<string, array> fields per issue key
     */
    protected function fetchReferenced(string $site, array $keys, ?int $updatedWithin, bool $areFinished): array
    {
        if ($keys === []) {
            return [];
        }

        $fetched = null;
        if ($updatedWithin !== null) {
            // An issue stored as unfinished that no longer is one has to be read again.
            $known = JiraIssue::where('site', $site)->whereIn('key', $keys)
                ->when($areFinished, fn($query) => $query->where('is_finished', true))
                ->pluck('key')->all();
            $updated = $known ? $this->jira->fetchIssuesUpdatedWithin($known, $updatedWithin, $site) : [];
            if ($updated !== null) {
                $fetched = $updated + $this->jira->fetchIssues(array_values(array_diff($keys, $known)), $site);
            }
        }
        $fetched ??= $this->jira->fetchIssues($keys, $site);

        return array_filter($fetched, fn(?array $fields) => $fields !== null);
    }
}
