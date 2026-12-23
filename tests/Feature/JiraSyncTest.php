<?php

namespace Tests\Feature;

use App\Models\JiraIssue;
use App\Models\Setting;
use App\Services\Jira;
use App\Services\JiraSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class JiraSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        // Settings are kept in memory between tests.
        Setting::setValue(Jira::SITES, null);
        Setting::setValue(Jira::PROJECTS, null);
        parent::tearDown();
    }

    public function test_it_stores_unfinished_and_referenced_issues_and_removes_the_others(): void
    {
        config(['services.jira' => ['url' => 'https://acme.atlassian.net', 'email' => 'bot@example.com', 'api_token' => 'test']]);
        JiraIssue::create(['site' => 'https://acme.atlassian.net', 'key' => 'ABC-1', 'status' => 'Backlog', 'is_finished' => false]);
        JiraIssue::create(['site' => 'https://acme.atlassian.net', 'key' => 'ABC-9', 'status' => 'Backlog', 'is_finished' => false]);
        JiraIssue::create(['site' => 'https://removed.atlassian.net', 'key' => 'OLD-1', 'status' => 'Backlog', 'is_finished' => false]);
        Http::fake(fn(Request $request) => Http::response(match (true) {
            str_contains($request->url(), '/issue/ABC-3') => ['key' => 'ABC-3', 'fields' => ['status' => ['name' => 'Done', 'statusCategory' => ['key' => 'done']]]],
            isset($request['nextPageToken']) => ['issues' => [['key' => 'ABC-2', 'fields' => ['status' => ['name' => 'To Do']]]]],
            default => ['nextPageToken' => 'page-2', 'issues' => [['key' => 'ABC-1', 'fields' => [
                'summary' => 'Fix login',
                'status' => ['name' => 'In Progress', 'statusCategory' => ['key' => 'indeterminate']],
                'issuetype' => ['name' => 'Bug'],
                'priority' => ['name' => 'High'],
                'assignee' => ['accountId' => 'acc:jane'],
                'updated' => '2026-12-23T12:00:00.000+0200',
            ]]]],
        }));

        $this->sync(['https://acme.atlassian.net' => ['ABC-1', 'ABC-3']], null);

        $this->assertSame(['ABC-1' => false, 'ABC-2' => false, 'ABC-3' => true], JiraIssue::orderBy('key')->pluck('is_finished', 'key')->all());
        $issue = JiraIssue::firstWhere('key', 'ABC-1');
        $this->assertSame(['Fix login', 'In Progress', 'Bug', 'High', 'acc:jane'], [$issue->summary, $issue->status, $issue->type, $issue->priority, $issue->assignee['accountId']]);
        $this->assertTrue($issue->issue_updated_on->equalTo('2026-12-23T10:00:00Z'));
    }

    public function test_a_quick_sync_reads_a_referenced_issue_again_once_it_is_finished(): void
    {
        config(['services.jira' => ['url' => 'https://acme.atlassian.net', 'email' => 'bot@example.com', 'api_token' => 'test']]);
        JiraIssue::create(['site' => 'https://acme.atlassian.net', 'key' => 'ABC-1', 'status' => 'In Progress', 'is_finished' => false]);
        JiraIssue::create(['site' => 'https://acme.atlassian.net', 'key' => 'ABC-2', 'status' => 'Done', 'is_finished' => true]);
        Http::fake([
            '*/issue/ABC-1*' => Http::response(['key' => 'ABC-1', 'fields' => ['status' => ['name' => 'Done', 'statusCategory' => ['key' => 'done']]]]),
            '*/search/jql' => Http::response(['issues' => []]),
        ]);

        $this->sync(['https://acme.atlassian.net' => ['ABC-1', 'ABC-2']], 7);

        $this->assertSame(['ABC-1' => true, 'ABC-2' => true], JiraIssue::orderBy('key')->pluck('is_finished', 'key')->all());
        Http::assertNotSent(fn(Request $request) => str_contains($request->url(), '/issue/ABC-2'));
    }

    public function test_the_same_key_on_two_sites_is_two_issues(): void
    {
        config(['services.jira' => ['url' => 'https://acme.atlassian.net', 'email' => 'bot@example.com', 'api_token' => 'test']]);
        Setting::setValue(Jira::SITES, json_encode(['other' => 'https://other.atlassian.net']));
        Http::fake([
            'acme.atlassian.net/*' => Http::response(['issues' => [['key' => 'ABC-1', 'fields' => ['summary' => 'Acme issue', 'status' => ['name' => 'To Do']]]]]),
            'other.atlassian.net/*' => Http::response(['issues' => [['key' => 'ABC-1', 'fields' => ['summary' => 'Other issue', 'status' => ['name' => 'To Do']]]]]),
        ]);

        $this->sync([], null);

        $this->assertSame(2, JiraIssue::count());
        $this->assertSame('Acme issue', app(Jira::class)->getIssueSummary('ABC-1', 'acme'));
        $this->assertSame('Other issue', app(Jira::class)->getIssueSummary('ABC-1', 'other'));
    }

    public function test_a_site_that_cannot_be_read_keeps_its_issues(): void
    {
        config(['services.jira' => ['url' => 'https://acme.atlassian.net', 'email' => 'bot@example.com', 'api_token' => 'test']]);
        JiraIssue::create(['site' => 'https://acme.atlassian.net', 'key' => 'ABC-1', 'status' => 'Backlog', 'is_finished' => false]);
        Http::fake(['*' => Http::response([], 500)]);

        $this->sync([], null);

        $this->assertSame(['ABC-1'], JiraIssue::pluck('key')->all());
    }

    public function test_only_the_chosen_projects_of_a_site_are_synced(): void
    {
        config(['services.jira' => ['url' => 'https://acme.atlassian.net', 'email' => 'bot@example.com', 'api_token' => 'test']]);
        Setting::setValue(Jira::PROJECTS, json_encode(['https://acme.atlassian.net' => ['ABC', 'GONE']]));
        JiraIssue::create(['site' => 'https://acme.atlassian.net', 'key' => 'XYZ-1', 'status' => 'In Review', 'is_finished' => false]);
        Http::fake([
            '*/project/search*' => Http::response(['values' => [['key' => 'ABC', 'name' => 'Alpha']]]),
            '*/search/jql' => Http::response(['issues' => [['key' => 'ABC-1', 'fields' => ['status' => ['name' => 'To Do']]]]]),
        ]);

        $this->sync(['https://acme.atlassian.net' => ['ABC-1', 'XYZ-1']], null);

        $this->assertSame(['ABC-1'], JiraIssue::pluck('key')->all());
        Http::assertSent(fn(Request $request) => str_starts_with($request['jql'] ?? '', 'project in ("ABC") AND statusCategory != Done'));
        Http::assertNotSent(fn(Request $request) => str_contains($request->url(), '/issue/XYZ-1'));
    }

    private function sync(array $referencedKeys, ?int $updatedWithin): void
    {
        $sync = app(JiraSync::class);
        $sync->save($sync->fetch($referencedKeys, $updatedWithin), $referencedKeys);
    }
}
