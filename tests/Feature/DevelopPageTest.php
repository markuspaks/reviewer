<?php

namespace Tests\Feature;

use App\Auth\Role;
use App\Models\BitbucketUser;
use App\Models\JiraIssue;
use App\Models\JiraProject;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesUsers;
use Tests\TestCase;

class DevelopPageTest extends TestCase
{
    use CreatesUsers, RefreshDatabase;

    public function test_it_opens_with_the_users_own_tickets_that_are_not_in_review(): void
    {
        $user = $this->user([Role::DEVELOPER]);
        BitbucketUser::create(['uuid' => '{' . $user->uuid . '}', 'account_id' => 'acc:jane', 'nickname' => 'jane', 'data' => ['account_id' => 'acc:jane', 'nickname' => 'jane']]);
        JiraProject::create(['site' => 'https://acme.atlassian.net', 'key' => 'ABC', 'account_ids' => ['acc:jane', 'acc:john']]);
        $this->ticket('ABC-1', 'In Progress', 'acc:jane');
        $this->ticket('ABC-2', 'IN REVIEW', 'acc:jane');
        $this->ticket('ABC-3', 'Waiting Review', 'acc:jane');
        $this->ticket('ABC-4', 'Reviews Done', 'acc:jane');
        $this->ticket('ABC-5', 'In Progress', 'acc:john');
        $this->ticket('ABC-6', 'In Progress', null);
        $this->ticket('ABC-7', 'Done', 'acc:jane', isFinished: true);

        $response = $this->actingAs($user)->get('develop')->assertOk()
            ->assertSee('https://acme.atlassian.net/browse/ABC-1')
            ->assertSee('Develop ticket https://acme.atlassian.net/browse/ABC-1 with the reviewer MCP');

        $this->assertSame(['ABC-1', 'ABC-4'], $this->keys($response));
    }

    public function test_a_user_without_tickets_sees_none_instead_of_everyones(): void
    {
        $user = $this->user([Role::DEVELOPER]);
        BitbucketUser::create(['uuid' => '{' . $user->uuid . '}', 'account_id' => 'acc:jane', 'nickname' => 'jane', 'data' => ['account_id' => 'acc:jane', 'nickname' => 'jane']]);
        JiraProject::create(['site' => 'https://acme.atlassian.net', 'key' => 'ABC', 'account_ids' => ['acc:jane', 'acc:john']]);
        $this->ticket('ABC-1', 'In Progress', 'acc:john');

        $response = $this->actingAs($user)->get('develop')->assertSee('Total 0 tickets.');

        $this->assertSame([], $this->keys($response));
    }

    public function test_a_user_who_is_not_a_bitbucket_member_sees_no_tickets(): void
    {
        JiraProject::create(['site' => 'https://acme.atlassian.net', 'key' => 'ABC', 'account_ids' => ['acc:john']]);
        $this->ticket('ABC-1', 'In Progress', 'acc:john');

        $response = $this->actingAs($this->user([Role::DEVELOPER]))->get('develop?assignee=all')->assertOk();

        $this->assertSame([], $this->keys($response));
    }

    public function test_it_lists_only_the_tickets_of_the_jira_projects_the_user_may_browse(): void
    {
        $user = $this->user([Role::DEVELOPER]);
        BitbucketUser::create(['uuid' => '{' . $user->uuid . '}', 'account_id' => 'acc:jane', 'nickname' => 'jane', 'data' => ['account_id' => 'acc:jane', 'nickname' => 'jane']]);
        JiraProject::create(['site' => 'https://acme.atlassian.net', 'key' => 'ABC', 'account_ids' => ['acc:jane', 'acc:john']]);
        JiraProject::create(['site' => 'https://acme.atlassian.net', 'key' => 'XYZ', 'account_ids' => ['acc:john']]);
        JiraProject::create(['site' => 'https://other.atlassian.net', 'key' => 'ABC', 'account_ids' => ['acc:john']]);
        $this->ticket('ABC-1', 'In Progress', 'acc:john');
        $this->ticket('XYZ-1', 'In Progress', 'acc:john');
        $this->ticket('ABC-2', 'In Progress', 'acc:john', site: 'https://other.atlassian.net');
        $this->ticket('NEW-1', 'In Progress', 'acc:john');

        $response = $this->actingAs($user)->get('develop?assignee=all')->assertOk()->assertDontSee('XYZ')->assertDontSee('other.atlassian.net');

        $this->assertSame(['ABC-1'], $this->keys($response));
        $this->assertSame(['acme.atlassian.net/ABC'], array_keys($response->viewData('projects')));
    }

    public function test_it_filters_by_several_assignees_and_statuses(): void
    {
        $user = $this->user([Role::DEVELOPER]);
        BitbucketUser::create(['uuid' => '{' . $user->uuid . '}', 'account_id' => 'acc:jane', 'nickname' => 'jane', 'data' => ['account_id' => 'acc:jane', 'nickname' => 'jane']]);
        JiraProject::create(['site' => 'https://acme.atlassian.net', 'key' => 'ABC', 'account_ids' => ['acc:jane', 'acc:john']]);
        $this->ticket('ABC-1', 'In Progress', 'acc:jane');
        $this->ticket('ABC-2', 'On Hold', 'acc:john');
        $this->ticket('ABC-3', 'ON HOLD', null);
        $this->ticket('ABC-4', 'Backlog', 'acc:john');
        $this->actingAs($user);

        $this->assertSame(['ABC-1', 'ABC-2', 'ABC-3', 'ABC-4'], $this->keys($this->get('develop?assignee=all')));
        $this->assertSame(['ABC-2', 'ABC-4'], $this->keys($this->get('develop?assignee=acc:john')));
        $this->assertSame(['ABC-2', 'ABC-3', 'ABC-4'], $this->keys($this->get('develop?assignee=acc:john,none')));
        $this->assertSame(['ABC-1'], $this->keys($this->get('develop?assignee=acc:unknown')));

        $onHold = $this->get('develop?assignee=all&status[]=on+hold');
        $this->assertSame(2, $onHold->viewData('statuses')['on hold']['count']);
        $this->assertSame(['ABC-2', 'ABC-3'], $this->keys($onHold));
        $this->assertSame(['ABC-2', 'ABC-4'], $this->keys($this->get('develop?assignee=acc:john&status[]=on+hold&status[]=backlog')));
        $this->assertSame([], $this->keys($this->get('develop?status[]=backlog')->assertSee('Backlog 0')));
    }

    public function test_it_filters_by_project_and_keeps_the_same_prefix_of_two_sites_apart(): void
    {
        $this->ticket('ABC-1', 'Backlog', null);
        $this->ticket('ABC-2', 'On Hold', null);
        $this->ticket('SD-1', 'Backlog', null);
        $this->ticket('SD-2', 'Backlog', null, site: 'https://other.atlassian.net');
        $this->actingAs($this->withAccess($this->user([Role::DEVELOPER]), [], ['https://acme.atlassian.net' => ['ABC', 'SD'], 'https://other.atlassian.net' => ['SD']]));

        $page = $this->get('develop?assignee=all&project=acme.atlassian.net/SD')->assertOk()
            ->assertSee(['ABC 2', 'SD · acme.atlassian.net 1', 'SD · other.atlassian.net 1']);
        $this->assertSame(['SD-1'], $this->keys($page));
        $this->assertSame(['ABC-1'], $this->keys($this->get('develop?assignee=all&project=acme.atlassian.net/ABC&status[]=backlog')));
        $this->assertCount(4, $this->keys($this->get('develop?assignee=all&project=unknown')));
    }

    public function test_projects_without_tickets_of_the_selected_assignees_are_listed_last(): void
    {
        $this->ticket('ABC-1', 'Backlog', 'acc:john');
        $this->ticket('MNO-1', 'Backlog', 'acc:jane');
        $this->ticket('XYZ-1', 'Backlog', 'acc:jane');

        $this->actingAs($this->withAccess($this->user([Role::DEVELOPER]), [], ['https://acme.atlassian.net' => ['ABC', 'MNO', 'XYZ']]))->get('develop?assignee=acc:jane')->assertOk()
            ->assertSeeInOrder(['MNO 1', 'XYZ 1', 'ABC 0']);
    }

    private function ticket(string $key, string $status, ?string $accountId, bool $isFinished = false, string $site = 'https://acme.atlassian.net'): void
    {
        JiraIssue::create([
            'site' => $site,
            'key' => $key,
            'summary' => "Summary of $key",
            'status' => $status,
            'is_finished' => $isFinished,
            'assignee' => $accountId ? ['accountId' => $accountId, 'displayName' => $accountId] : null,
            'issue_updated_on' => now(),
        ]);
    }

    /**
     * @return string[] keys of the listed tickets, sorted
     */
    private function keys($response): array
    {
        return $response->viewData('tickets')->pluck('key')->sort()->values()->all();
    }
}
