<?php

namespace Tests\Feature;

use App\Auth\Role;
use App\Models\BitbucketUser;
use App\Models\JiraIssue;
use App\Models\PullRequestGroup;
use App\Models\PullRequestSnapshot;
use App\Models\Setting;
use App\Services\Jira;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesUsers;
use Tests\TestCase;

class ReviewsPageTest extends TestCase
{
    use CreatesUsers, RefreshDatabase;

    protected function tearDown(): void
    {
        // Settings are kept in memory between tests.
        Setting::setValue(Jira::SITES, null);
        parent::tearDown();
    }

    public function test_it_lists_the_tickets_in_review_with_or_without_pull_requests(): void
    {
        config(['services.jira.url' => 'https://acme.atlassian.net']);
        $this->issue('ABC-1', 'In Review');
        $this->issue('ABC-2', 'WAITING REVIEW');
        $this->issue('ABC-3', 'In Progress');
        $this->pullRequest('acme/api', 1, 'ABC-1');
        $this->pullRequest('acme/ui', 2, 'ABC-1');
        $this->pullRequest('acme/api', 3, 'ABC-3');
        $this->pullRequest('acme/api', 4, 'No ticket');

        $response = $this->actingAs($this->withAccess($this->user([Role::REVIEWER]), ['acme'], ['https://acme.atlassian.net' => ['ABC']]))->get('/')->assertOk()
            ->assertSee('Summary of ABC-2')->assertSee('https://acme.atlassian.net/browse/ABC-1');

        $this->assertSame(['ABC-1' => 2, 'ABC-2' => 0], $this->listed($response));
    }

    public function test_the_reviewer_filter_includes_tickets_without_pull_requests(): void
    {
        config(['services.jira.url' => 'https://acme.atlassian.net']);
        BitbucketUser::create(['uuid' => '{jane}', 'account_id' => 'acc:jane', 'nickname' => 'jane', 'workspaces' => ['acme'],
            'data' => ['uuid' => '{jane}', 'account_id' => 'acc:jane', 'nickname' => 'jane', 'links' => ['avatar' => ['href' => '']]]]);
        $this->issue('ABC-1', 'In Review', 'acc:jane');
        $this->issue('ABC-2', 'In Review', 'acc:jane');
        $this->issue('ABC-3', 'In Review', 'acc:john');
        $this->pullRequest('acme/api', 1, 'ABC-1');

        $response = $this->actingAs($this->withAccess($this->user([Role::REVIEWER]), ['acme'], ['https://acme.atlassian.net' => ['ABC']]))->get('/?reviewer={jane}')->assertOk()
            ->assertSee('jane: 2 tickets, 1 pull request');

        $this->assertSame(['ABC-1' => 1, 'ABC-2' => 0], $this->listed($response));
    }

    public function test_the_repository_filter_keeps_only_tickets_with_pull_requests_in_it(): void
    {
        config(['services.jira.url' => 'https://acme.atlassian.net']);
        $this->issue('ABC-1', 'In Review');
        $this->issue('ABC-2', 'In Review');
        $this->issue('ABC-3', 'In Review');
        $this->pullRequest('acme/api', 1, 'ABC-1');
        $this->pullRequest('acme/ui', 2, 'ABC-1');
        $this->pullRequest('acme/ui', 3, 'ABC-2');

        $response = $this->actingAs($this->withAccess($this->user([Role::REVIEWER]), ['acme'], ['https://acme.atlassian.net' => ['ABC']]))->get('/?repository=acme/api')->assertOk();

        $this->assertSame(['ABC-1' => 1], $this->listed($response));
        $this->assertSame(['tickets' => 2, 'pull_requests' => 2], $response->viewData('repositories')['acme/ui']);
    }

    public function test_the_project_filter_includes_tickets_without_pull_requests(): void
    {
        config(['services.jira.url' => 'https://acme.atlassian.net']);
        $this->issue('ABC-1', 'In Review');
        $this->issue('ABC-2', 'In Review');
        $this->issue('XYZ-1', 'In Review');
        $this->pullRequest('acme/api', 1, 'ABC-1');
        $this->pullRequest('acme/ui', 2, 'XYZ-1');

        $response = $this->actingAs($this->withAccess($this->user([Role::REVIEWER]), ['acme'], ['https://acme.atlassian.net' => ['ABC', 'XYZ']]))->get('/?project=acme.atlassian.net/ABC')->assertOk()
            ->assertSee('ABC 2 (1)')->assertSee('XYZ 1 (1)');

        $this->assertSame(['ABC-1' => 1, 'ABC-2' => 0], $this->listed($response));
        $this->assertSame(['acme/api'], array_keys($response->viewData('repositories')));
    }

    public function test_projects_without_tickets_of_the_selected_reviewers_are_listed_last(): void
    {
        BitbucketUser::create(['uuid' => '{jane}', 'account_id' => 'acc:jane', 'nickname' => 'jane', 'workspaces' => ['acme'],
            'data' => ['uuid' => '{jane}', 'account_id' => 'acc:jane', 'nickname' => 'jane', 'links' => ['avatar' => ['href' => '']]]]);
        $this->issue('ABC-1', 'In Review', 'acc:john');
        $this->issue('XYZ-1', 'In Review', 'acc:jane');

        $this->actingAs($this->withAccess($this->user([Role::REVIEWER]), ['acme'], ['https://acme.atlassian.net' => ['ABC', 'XYZ']]))->get('/?reviewer={jane}')->assertOk()
            ->assertSeeInOrder(['XYZ 1 (0)', 'ABC 0 (0)']);
    }

    public function test_the_same_number_on_two_sites_is_two_tickets(): void
    {
        config(['services.jira.url' => 'https://acme.atlassian.net']);
        Setting::setValue(Jira::SITES, json_encode(['other' => 'https://other.atlassian.net']));
        $this->issue('ABC-1', 'In Review');
        $this->issue('ABC-1', 'In Review', site: 'https://other.atlassian.net');
        $this->pullRequest('acme/api', 1, 'ABC-1');
        $this->pullRequest('acme/ui', 2, 'ABC-1');
        $this->pullRequest('other/app', 3, 'ABC-1');

        $groups = $this->actingAs($this->withAccess($this->user([Role::REVIEWER]), ['acme', 'other'], ['https://acme.atlassian.net' => ['ABC'], 'https://other.atlassian.net' => ['ABC']]))->get('/')->assertOk()->viewData('groups');

        $counts = [];
        foreach ($groups as $group) {
            $counts[$group->getUrl()] = $group->count();
        }
        ksort($counts);
        $this->assertSame(['https://acme.atlassian.net/browse/ABC-1' => 2, 'https://other.atlassian.net/browse/ABC-1' => 1], $counts);
    }

    private function issue(string $key, string $status, ?string $accountId = null, string $site = 'https://acme.atlassian.net'): void
    {
        JiraIssue::create([
            'site' => $site,
            'key' => $key,
            'summary' => "Summary of $key",
            'status' => $status,
            'is_finished' => false,
            'assignee' => $accountId ? ['accountId' => $accountId, 'displayName' => $accountId] : null,
            'issue_updated_on' => now(),
        ]);
    }

    private function pullRequest(string $repository, int $id, string $title): void
    {
        $author = ['uuid' => '{ann}', 'account_id' => 'acc:ann', 'nickname' => 'ann', 'links' => ['avatar' => ['href' => '']]];
        PullRequestSnapshot::create([
            'repository' => $repository,
            'pull_request_id' => $id,
            'data' => [
                'id' => $id,
                'title' => $title,
                'author' => $author,
                'participants' => [],
                'source' => ['branch' => ['name' => 'feature'], 'repository' => ['full_name' => $repository]],
                'destination' => ['branch' => ['name' => 'main'], 'repository' => ['full_name' => $repository]],
                'links' => ['html' => ['href' => "https://bitbucket.org/$repository/pull-requests/$id"]],
                'updated_on' => '2026-12-01T10:00:00+00:00',
            ],
            'pull_request_updated_on' => '2026-12-01 10:00:00',
        ]);
    }

    /**
     * @return array<string, int> number of pull requests per listed ticket, by key
     */
    private function listed($response): array
    {
        $groups = [];
        foreach ($response->viewData('groups') as $group) {
            /** @var PullRequestGroup $group */
            $groups[$group->getIssueKey()] = $group->count();
        }
        ksort($groups);

        return $groups;
    }
}
