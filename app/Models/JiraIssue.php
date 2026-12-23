<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Jira issue that is unfinished or referenced by an open pull request, as last synced from Jira.
 * Identified by site and key: two sites can have the same key.
 *
 * @property string $site Jira site URL without a trailing slash
 * @property string $key
 * @property string|null $summary
 * @property string $status
 * @property bool $is_finished
 * @property string|null $type
 * @property string|null $priority
 * @property array|null $assignee Jira user (accountId, displayName, avatarUrls, ...)
 * @property Carbon|null $issue_updated_on
 */
class JiraIssue extends Model
{
    protected $fillable = ['site', 'key', 'summary', 'status', 'is_finished', 'type', 'priority', 'assignee', 'issue_updated_on'];

    protected function casts(): array
    {
        return ['is_finished' => 'boolean', 'assignee' => 'array', 'issue_updated_on' => 'datetime'];
    }

    public function getUrl(): string
    {
        return $this->site . '/browse/' . rawurlencode($this->key);
    }

    /**
     * The issue's project as site host and prefix (acme.atlassian.net/ABC): two sites can have the same prefix.
     */
    public function projectKey(): string
    {
        return parse_url($this->site, PHP_URL_HOST) . '/' . strstr($this->key, '-', true);
    }

    /**
     * The projects of the issues by prefix, with the site when several have that prefix.
     *
     * @param iterable<JiraIssue> $issues
     * @return array<string, string> label per project key
     */
    public static function projectLabels(iterable $issues): array
    {
        $prefixes = [];
        foreach ($issues as $issue) {
            $prefixes[$issue->projectKey()] = strstr($issue->key, '-', true);
        }
        $uses = array_count_values($prefixes);

        $labels = [];
        foreach ($prefixes as $project => $prefix) {
            $labels[$project] = $uses[$prefix] > 1 ? "$prefix · " . strstr($project, '/', true) : $prefix;
        }
        natcasesort($labels);

        return $labels;
    }

    /**
     * Status names differ in case between Jira projects ("On Hold", "ON HOLD"); they count as one status.
     */
    public function statusKey(): string
    {
        return mb_strtolower($this->status);
    }

    public function isInReview(): bool
    {
        return in_array($this->statusKey(), array_map(mb_strtolower(...), config('reviewer.review_statuses')), true);
    }
}
