<?php

namespace Tests\Feature;

use App\Auth\Role;
use App\Mail\TicketsInReview;
use App\Mcp\Servers\ReviewerServer;
use App\Mcp\Tools\AddReviewComment;
use App\Mcp\Tools\AddTicketComment;
use App\Mcp\Tools\DeleteReviewComments;
use App\Mcp\Tools\DevelopTicket;
use App\Mcp\Tools\EditReviewComment;
use App\Mcp\Tools\GetPreviousComments;
use App\Mcp\Tools\GetPullRequest;
use App\Mcp\Tools\GetPullRequestComments;
use App\Mcp\Tools\GetPullRequestDiff;
use App\Mcp\Tools\ListAgentFiles;
use App\Mcp\Tools\ResolveCommentThread;
use App\Mcp\Tools\ReviewTicket;
use App\Mcp\Tools\SaveAgentFile;
use App\Mcp\Tools\SelfReview;
use App\Models\AgentFile;
use App\Models\BitbucketUser;
use App\Models\JiraIssue;
use App\Models\JiraProject;
use App\Models\PullRequestSnapshot;
use App\Models\Setting;
use App\Models\User;
use App\Services\Jira;
use App\Services\JiraSync;
use App\Services\Sync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\CreatesUsers;
use Tests\TestCase;

/**
 * A user sees here what their Atlassian account sees: the Bitbucket workspaces they are a member of and the Jira
 * projects they may browse, in the UI and through MCP alike.
 */
class AccessTest extends TestCase
{
    use CreatesUsers, RefreshDatabase;

    protected function tearDown(): void
    {
        // Settings are kept in memory between tests.
        Setting::setValue(Jira::SITES, null);
        Setting::setValue(Sync::REPOSITORY_UPDATED_ON, null);
        parent::tearDown();
    }

    public function test_the_reviews_page_lists_only_the_users_projects_workspaces_and_fellow_members(): void
    {
        config(['services.jira.url' => 'https://acme.atlassian.net']);
        $user = $this->user([Role::REVIEWER]);
        BitbucketUser::create(['uuid' => '{' . $user->uuid . '}', 'account_id' => 'acc:hendrik', 'nickname' => 'hendrik', 'workspaces' => ['acme'],
            'data' => ['uuid' => '{' . $user->uuid . '}', 'account_id' => 'acc:hendrik', 'nickname' => 'hendrik', 'links' => ['avatar' => ['href' => '']]]]);
        BitbucketUser::create(['uuid' => '{ann}', 'account_id' => 'acc:ann', 'nickname' => 'ann', 'workspaces' => ['acme', 'other'],
            'data' => ['uuid' => '{ann}', 'account_id' => 'acc:ann', 'nickname' => 'ann', 'links' => ['avatar' => ['href' => '']]]]);
        BitbucketUser::create(['uuid' => '{olaf}', 'account_id' => 'acc:olaf', 'nickname' => 'olaf', 'workspaces' => ['other'],
            'data' => ['uuid' => '{olaf}', 'account_id' => 'acc:olaf', 'nickname' => 'olaf', 'links' => ['avatar' => ['href' => '']]]]);
        JiraProject::create(['site' => 'https://acme.atlassian.net', 'key' => 'ABC', 'account_ids' => ['acc:hendrik', 'acc:ann']]);
        JiraProject::create(['site' => 'https://acme.atlassian.net', 'key' => 'SECRET', 'account_ids' => ['acc:ann']]);
        foreach (['ABC-1', 'ABC-2', 'SECRET-1'] as $key) {
            JiraIssue::create(['site' => 'https://acme.atlassian.net', 'key' => $key, 'summary' => "Summary of $key", 'status' => 'In Review',
                'is_finished' => false, 'assignee' => ['accountId' => 'acc:ann'], 'issue_updated_on' => now()]);
        }
        foreach ([['acme/api', 1, 'ABC-1'], ['other/app', 2, 'ABC-1'], ['acme/api', 3, 'SECRET-1']] as [$repository, $id, $key]) {
            PullRequestSnapshot::create(['repository' => $repository, 'pull_request_id' => $id, 'jira_issue_key' => $key, 'pull_request_updated_on' => '2026-12-01 10:00:00',
                'data' => ['id' => $id, 'title' => "$key Change", 'participants' => [], 'updated_on' => '2026-12-01T10:00:00+00:00',
                    'author' => ['uuid' => '{ann}', 'account_id' => 'acc:ann', 'nickname' => 'ann', 'links' => ['avatar' => ['href' => '']]],
                    'source' => ['branch' => ['name' => 'feature'], 'repository' => ['full_name' => $repository]],
                    'destination' => ['branch' => ['name' => 'main'], 'repository' => ['full_name' => $repository]],
                    'links' => ['html' => ['href' => "https://bitbucket.org/$repository/pull-requests/$id"]]]]);
        }

        $response = $this->actingAs($user)->get('/')->assertOk()
            ->assertSee('Summary of ABC-2')->assertDontSee('SECRET')->assertDontSee('other/app')->assertDontSee('olaf');

        $listed = [];
        foreach ($response->viewData('groups') as $group) {
            $listed[$group->getIssueKey()] = array_map(fn($pullRequest) => $pullRequest->getRepository(), $group->getPullRequests());
        }
        ksort($listed);
        $this->assertSame(['ABC-1' => ['acme/api'], 'ABC-2' => []], $listed);
        $this->assertSame(['acme'], array_keys($response->viewData('workspaces')));
        $this->assertSame(['{ann}', '{' . $user->uuid . '}'], array_keys($response->viewData('users')));
        $this->assertSame(2, $response->viewData('users')['{ann}']['tickets']);
    }

    public function test_nobody_sees_anything_before_the_memberships_are_synced(): void
    {
        config(['services.jira.url' => 'https://acme.atlassian.net']);
        $user = $this->user([Role::REVIEWER, Role::DEVELOPER]);
        BitbucketUser::create(['uuid' => '{' . $user->uuid . '}', 'account_id' => 'acc:hendrik', 'nickname' => 'hendrik', 'data' => ['nickname' => 'hendrik']]);
        JiraIssue::create(['site' => 'https://acme.atlassian.net', 'key' => 'ABC-1', 'status' => 'In Review', 'is_finished' => false, 'issue_updated_on' => now()]);
        JiraIssue::create(['site' => 'https://acme.atlassian.net', 'key' => 'ABC-2', 'status' => 'Backlog', 'is_finished' => false, 'issue_updated_on' => now()]);

        $this->assertSame([], $this->actingAs($user)->get('/')->assertOk()->viewData('groups'));
        $this->assertCount(0, $this->actingAs($user)->get('develop?assignee=all')->assertOk()->viewData('tickets'));
        $this->actingAs($user)->get('pull-requests/acme/api/7')->assertForbidden();
    }

    public function test_a_pull_request_of_another_workspace_is_refused_on_every_page_action(): void
    {
        $user = $this->user([Role::REVIEWER]);
        BitbucketUser::create(['uuid' => '{' . $user->uuid . '}', 'account_id' => 'acc:hendrik', 'nickname' => 'hendrik', 'workspaces' => ['acme'], 'data' => ['nickname' => 'hendrik']]);
        $user->forceFill(['bitbucket_api_token' => 'token'])->save();
        Http::fake();

        $this->actingAs($user)->get('pull-requests/other/app/7')->assertForbidden()
            ->assertSee('isn\'t a member of the Bitbucket workspace "other"');
        $this->actingAs($user)->getJson('pull-requests/OTHER/app/7/file?path=a.php')->assertForbidden()
            ->assertJsonPath('message', 'Your Atlassian account (Jane) isn\'t a member of the Bitbucket workspace "OTHER", so Reviewer doesn\'t give you OTHER/app. '
                . 'It reads the memberships from Bitbucket every ' . config('reviewer.full_sync_minutes') . ' minutes.');
        $this->actingAs($user)->postJson('pull-requests/other/app/7/drafts', ['content' => 'x'])->assertForbidden();
        $this->actingAs($user)->putJson('pull-requests/other/app/7/review-state', ['state' => 'approved'])->assertForbidden();

        Http::assertNothingSent();
    }

    public function test_the_review_page_hides_the_summary_of_a_ticket_the_user_may_not_browse(): void
    {
        config(['services.jira' => ['url' => 'https://acme.atlassian.net', 'email' => 'bot@example.com', 'api_token' => 'test']]);
        $user = $this->user([Role::REVIEWER]);
        BitbucketUser::create(['uuid' => '{' . $user->uuid . '}', 'account_id' => 'acc:hendrik', 'nickname' => 'hendrik', 'workspaces' => ['acme'], 'data' => ['nickname' => 'hendrik']]);
        $user->forceFill(['bitbucket_api_token' => 'token'])->save();
        JiraProject::create(['site' => 'https://acme.atlassian.net', 'key' => 'ABC', 'account_ids' => ['acc:hendrik']]);
        JiraProject::create(['site' => 'https://acme.atlassian.net', 'key' => 'SECRET', 'account_ids' => ['acc:ann']]);
        JiraIssue::create(['site' => 'https://acme.atlassian.net', 'key' => 'ABC-1', 'summary' => 'OPEN SUMMARY', 'status' => 'In Review', 'is_finished' => false]);
        JiraIssue::create(['site' => 'https://acme.atlassian.net', 'key' => 'SECRET-1', 'summary' => 'SECRET SUMMARY', 'status' => 'In Review', 'is_finished' => false]);
        Http::fake(fn(Request $request) => match (true) {
            str_contains($request->url(), '/diff') => Http::response(''),
            str_contains($request->url(), '/comments') => Http::response(['values' => []]),
            default => Http::response(['id' => 7, 'title' => str_contains($request->url(), '/pullrequests/8') ? 'SECRET-1 Change' : 'ABC-1 Change', 'state' => 'OPEN',
                'author' => ['uuid' => '{ann}', 'display_name' => 'Ann', 'links' => ['avatar' => ['href' => '']]], 'participants' => [], 'reviewers' => [],
                'source' => ['branch' => ['name' => 'feature'], 'commit' => ['hash' => 'aaa']], 'destination' => ['branch' => ['name' => 'main'], 'commit' => ['hash' => 'bbb']],
                'links' => ['html' => ['href' => 'https://bitbucket.org/acme/api/pull-requests/7']], 'updated_on' => '2026-12-01T10:00:00+00:00', 'created_on' => '2026-12-01T10:00:00+00:00']),
        });

        $this->actingAs($user)->get('pull-requests/acme/api/7')->assertOk()->assertSee('OPEN SUMMARY');
        $this->actingAs($user)->get('pull-requests/acme/api/8')->assertOk()->assertSee('SECRET-1')->assertDontSee('SECRET SUMMARY');
    }

    public function test_the_files_page_shows_and_changes_only_the_files_of_the_users_workspaces(): void
    {
        $user = $this->user([Role::CODE_RULES_MANAGER]);
        BitbucketUser::create(['uuid' => '{' . $user->uuid . '}', 'account_id' => 'acc:hendrik', 'nickname' => 'hendrik', 'workspaces' => ['acme'], 'data' => ['nickname' => 'hendrik']]);
        Setting::setValue(Sync::REPOSITORY_UPDATED_ON, json_encode(['acme/api' => null, 'other/app' => null]));
        AgentFile::create(['name' => 'global.md', 'kind' => 'code', 'content' => 'GLOBAL RULE']);
        $own = AgentFile::create(['repository' => 'acme/api', 'name' => 'own.md', 'kind' => 'code', 'content' => 'ACME RULE']);
        $foreign = AgentFile::create(['repository' => 'other/app', 'name' => 'foreign.md', 'kind' => 'code', 'content' => 'OTHER RULE']);

        $page = $this->actingAs($user)->get('files')->assertOk()->assertSee('GLOBAL RULE')->assertSee('ACME RULE')
            ->assertDontSee('OTHER RULE')->assertDontSee('other/app');
        $this->assertSame(['acme/api'], $page->viewData('repositories'));

        $this->actingAs($user)->post('files', ['repository' => 'other/app', 'name' => 'new.md', 'kind' => 'code', 'content' => 'X'])->assertForbidden();
        $this->actingAs($user)->put("files/{$foreign->id}", ['repository' => 'other/app', 'name' => 'foreign.md', 'kind' => 'code', 'content' => 'CHANGED'])->assertForbidden();
        $this->actingAs($user)->put("files/{$own->id}", ['repository' => 'other/app', 'name' => 'own.md', 'kind' => 'code', 'content' => 'MOVED'])->assertForbidden();
        $this->actingAs($user)->delete("files/{$foreign->id}")->assertForbidden();
        $this->actingAs($user)->put("files/{$own->id}", ['repository' => 'acme/api', 'name' => 'own.md', 'kind' => 'code', 'content' => 'CHANGED'])->assertRedirect();

        $this->assertSame(['CHANGED', 'OTHER RULE'], [$own->fresh()->content, $foreign->fresh()->content]);
        $this->assertSame(3, AgentFile::count());
    }

    public function test_the_account_page_names_what_the_user_sees(): void
    {
        $user = $this->user([Role::DEVELOPER]);
        BitbucketUser::create(['uuid' => '{' . $user->uuid . '}', 'account_id' => 'acc:hendrik', 'nickname' => 'hendrik', 'workspaces' => ['acme'], 'data' => ['nickname' => 'hendrik']]);
        JiraProject::create(['site' => 'https://acme.atlassian.net', 'key' => 'ABC', 'account_ids' => ['acc:hendrik']]);
        JiraProject::create(['site' => 'https://acme.atlassian.net', 'key' => 'SECRET', 'account_ids' => ['acc:ann']]);

        $this->actingAs($user)->get('configuration')->assertOk()
            ->assertSeeInOrder(['What you see', 'Workspaces:', 'acme', 'Jira projects:', 'acme.atlassian.net: ABC'])->assertDontSee('SECRET');
    }

    public function test_the_pull_request_tools_refuse_a_repository_of_another_workspace(): void
    {
        config(['bitbucket.connections.alternative' => ['username' => 'bot@example.com', 'password' => 'token']]);
        $user = $this->user();
        BitbucketUser::create(['uuid' => '{' . $user->uuid . '}', 'account_id' => 'acc:hendrik', 'nickname' => 'hendrik', 'workspaces' => ['acme'], 'data' => ['nickname' => 'hendrik']]);
        $user->forceFill(['bitbucket_api_token' => 'token'])->save();
        PullRequestSnapshot::create(['repository' => 'other/app', 'pull_request_id' => 8, 'jira_issue_key' => 'ABC-1', 'pull_request_updated_on' => '2026-12-01 10:00:00',
            'data' => ['title' => 'ABC-1 SECRET CHANGE', 'author' => ['display_name' => 'Ann'], 'source' => ['branch' => ['name' => 'feature']],
                'destination' => ['branch' => ['name' => 'main']], 'updated_on' => '2026-12-01T10:00:00+00:00']]);
        Http::fake();
        $refusal = 'Your Atlassian account (Jane) isn\'t a member of the Bitbucket workspace "other", so Reviewer doesn\'t give you other/app. '
            . 'It reads the memberships from Bitbucket every ' . config('reviewer.full_sync_minutes') . ' minutes.';
        $pullRequest = ['repository' => 'other/app', 'pull_request_id' => 8];
        $author = ['model' => 'M', 'effort' => 'low'];

        $server = ReviewerServer::actingAs($user);
        $server->tool(GetPullRequest::class, $pullRequest)->assertHasErrors([$refusal]);
        $server->tool(GetPullRequestDiff::class, $pullRequest)->assertHasErrors([$refusal]);
        $server->tool(GetPullRequestComments::class, $pullRequest)->assertHasErrors([$refusal]);
        $server->tool(AddReviewComment::class, $pullRequest + $author + ['content' => 'x'])->assertHasErrors([$refusal]);
        $server->tool(EditReviewComment::class, $pullRequest + $author + ['draft_id' => 1, 'content' => 'x'])->assertHasErrors([$refusal]);
        $server->tool(DeleteReviewComments::class, $pullRequest + ['draft_ids' => [1]])->assertHasErrors([$refusal]);
        $server->tool(ResolveCommentThread::class, $pullRequest + ['comment_id' => 1])->assertHasErrors([$refusal]);
        $server->tool(GetPreviousComments::class, ['repository' => 'other/app'])->assertHasErrors([$refusal]);

        Http::assertNothingSent();
    }

    public function test_the_ticket_tools_refuse_a_ticket_of_a_project_the_user_may_not_browse(): void
    {
        config(['services.jira' => ['url' => 'https://acme.atlassian.net', 'email' => 'bot@example.com', 'api_token' => 'test']]);
        Setting::setValue(Jira::SITES, json_encode(['other' => 'https://other.atlassian.net']));
        $user = $this->user();
        BitbucketUser::create(['uuid' => '{' . $user->uuid . '}', 'account_id' => 'acc:hendrik', 'nickname' => 'hendrik', 'workspaces' => ['acme'], 'data' => ['nickname' => 'hendrik']]);
        JiraProject::create(['site' => 'https://acme.atlassian.net', 'key' => 'SECRET', 'account_ids' => ['acc:ann']]);
        JiraProject::create(['site' => 'https://other.atlassian.net', 'key' => 'SECRET', 'account_ids' => ['acc:ann']]);
        Http::fake();
        $refusal = 'Your Atlassian account (Jane) may not browse the Jira project SECRET on https://acme.atlassian.net or https://other.atlassian.net, '
            . 'so Reviewer doesn\'t give you SECRET-1. It reads who may browse a project from Jira every ' . config('reviewer.full_sync_minutes') . ' minutes.';

        $server = ReviewerServer::actingAs($user);
        $server->tool(ReviewTicket::class, ['ticket' => 'SECRET-1'])->assertHasErrors([$refusal]);
        $server->tool(DevelopTicket::class, ['ticket' => 'SECRET-1', 'repositories' => ['acme/api']])->assertHasErrors([$refusal]);
        $server->tool(SelfReview::class, ['ticket' => 'SECRET-1', 'repositories' => ['acme/api']])->assertHasErrors([$refusal]);
        $server->tool(AddTicketComment::class, ['ticket' => 'SECRET-1', 'content' => 'x', 'visibility' => 'internal', 'model' => 'M', 'effort' => 'low'])->assertHasErrors([$refusal]);
        $server->tool(ReviewTicket::class, ['ticket' => 'https://other.atlassian.net/browse/SECRET-1'])
            ->assertHasErrors(['Your Atlassian account (Jane) may not browse the Jira project SECRET on https://other.atlassian.net, '
                . 'so Reviewer doesn\'t give you SECRET-1. It reads who may browse a project from Jira every ' . config('reviewer.full_sync_minutes') . ' minutes.']);

        Http::assertNothingSent();
    }

    public function test_a_ticket_is_read_only_from_the_site_and_with_the_pull_requests_the_user_has_access_to(): void
    {
        config(['services.jira' => ['url' => 'https://acme.atlassian.net', 'email' => 'bot@example.com', 'api_token' => 'test']]);
        Setting::setValue(Jira::SITES, json_encode(['other' => 'https://other.atlassian.net']));
        $user = $this->user();
        BitbucketUser::create(['uuid' => '{' . $user->uuid . '}', 'account_id' => 'acc:hendrik', 'nickname' => 'hendrik', 'workspaces' => ['acme'], 'data' => ['nickname' => 'hendrik']]);
        JiraProject::create(['site' => 'https://acme.atlassian.net', 'key' => 'ABC', 'account_ids' => ['acc:hendrik']]);
        JiraProject::create(['site' => 'https://other.atlassian.net', 'key' => 'ABC', 'account_ids' => ['acc:ann']]);
        AgentFile::create(['repository' => 'other/app', 'name' => 'rules.md', 'kind' => 'code', 'content' => 'OTHER RULE']);
        foreach ([['acme/api', 7], ['acme-extra/api', 9]] as [$repository, $id]) {
            PullRequestSnapshot::create(['repository' => $repository, 'pull_request_id' => $id, 'jira_issue_key' => 'ABC-1', 'pull_request_updated_on' => '2026-12-01 10:00:00',
                'data' => ['title' => 'ABC-1 Change', 'author' => ['display_name' => 'Ann'], 'source' => ['branch' => ['name' => 'feature']],
                    'destination' => ['branch' => ['name' => 'main']], 'updated_on' => '2026-12-01T10:00:00+00:00']]);
        }
        Http::fake([
            'acme.atlassian.net/rest/api/3/issue/ABC-1*' => Http::response(['key' => 'ABC-1', 'fields' => ['summary' => 'ACME TICKET', 'comment' => ['comments' => [], 'total' => 0]]]),
            'other.atlassian.net/*' => Http::response(['key' => 'ABC-1', 'fields' => ['summary' => 'OTHER TICKET']]),
        ]);

        $server = ReviewerServer::actingAs($user);
        $server->tool(ReviewTicket::class, ['ticket' => 'ABC-1'])->assertOk()
            ->assertSee(['ACME TICKET', 'Open pull requests (1)', 'acme/api #7'])->assertDontSee(['OTHER TICKET', 'acme-extra/api']);
        $server->tool(DevelopTicket::class, ['ticket' => 'ABC-1', 'repositories' => ['acme/api', 'other/app']])
            ->assertHasErrors(['Your Atlassian account (Jane) isn\'t a member of the Bitbucket workspace "other", so Reviewer doesn\'t give you other/app. '
                . 'It reads the memberships from Bitbucket every ' . config('reviewer.full_sync_minutes') . ' minutes.']);
        $server->tool(SelfReview::class, ['ticket' => 'ABC-1', 'repositories' => ['other/app']])->assertHasErrors();

        Http::assertNotSent(fn(Request $request) => str_contains($request->url(), 'other.atlassian.net'));
    }

    public function test_jira_is_asked_about_a_project_without_synced_issues(): void
    {
        config(['services.jira' => ['url' => 'https://acme.atlassian.net', 'email' => 'bot@example.com', 'api_token' => 'test']]);
        $user = $this->user();
        BitbucketUser::create(['uuid' => '{' . $user->uuid . '}', 'account_id' => 'acc:hendrik', 'nickname' => 'hendrik', 'workspaces' => ['acme'], 'data' => ['nickname' => 'hendrik']]);
        Http::fake(fn(Request $request) => match (true) {
            str_contains($request->url(), '/user/permission/search') => match ($request['projectKey']) {
                'NEW' => Http::response([['accountId' => 'acc:hendrik']]),
                'SECRET' => Http::response([]),
                'GONE' => Http::response(['errorMessages' => ['No project']], 404),
                default => Http::response('Forbidden', 403),
            },
            default => Http::response(['key' => 'NEW-1', 'fields' => ['summary' => 'NEW TICKET', 'comment' => ['comments' => [], 'total' => 0]]]),
        });

        $server = ReviewerServer::actingAs($user);
        $server->tool(ReviewTicket::class, ['ticket' => 'NEW-1'])->assertOk()->assertSee('NEW TICKET');
        $server->tool(ReviewTicket::class, ['ticket' => 'NEW-2'])->assertOk();
        foreach (['SECRET-1', 'GONE-1', 'BROKEN-1'] as $ticket) {
            $server->tool(ReviewTicket::class, ['ticket' => $ticket])->assertHasErrors();
        }

        Http::assertSent(fn(Request $request) => str_contains($request->url(), '/user/permission/search')
            && $request['accountId'] === 'acc:hendrik' && $request['permissions'] === 'BROWSE_PROJECTS' && $request['projectKey'] === 'NEW');
        // The answer is kept for a while: NEW was asked about once for two tickets.
        Http::assertSentCount(6);
    }

    public function test_the_rules_file_tools_give_and_save_only_the_files_of_the_users_workspaces(): void
    {
        $user = $this->user();
        BitbucketUser::create(['uuid' => '{' . $user->uuid . '}', 'account_id' => 'acc:hendrik', 'nickname' => 'hendrik', 'workspaces' => ['acme'], 'data' => ['nickname' => 'hendrik']]);
        AgentFile::create(['name' => 'global.md', 'kind' => 'code', 'content' => 'GLOBAL RULE']);
        AgentFile::create(['repository' => 'acme/api', 'name' => 'own.md', 'kind' => 'code', 'content' => 'ACME RULE']);
        AgentFile::create(['repository' => 'other/app', 'name' => 'foreign.md', 'kind' => 'code', 'content' => 'OTHER RULE']);

        $server = ReviewerServer::actingAs($user);
        $server->tool(ListAgentFiles::class, [])->assertOk()->assertSee(['Files for agents (2)', 'global.md', 'own.md'])->assertDontSee(['foreign.md', 'other/app']);
        $server->tool(ListAgentFiles::class, ['repository' => 'acme/api'])->assertOk()->assertSee('ACME RULE');
        $server->tool(ListAgentFiles::class, ['repository' => 'other/app'])->assertHasErrors();
        $server->tool(SaveAgentFile::class, ['repository' => 'other/app', 'name' => 'foreign.md', 'content' => 'X', 'mode' => 'replace', 'model' => 'M', 'effort' => 'low'])->assertHasErrors();
        $server->tool(SaveAgentFile::class, ['repository' => 'other/app', 'name' => 'new.md', 'content' => 'X', 'model' => 'M', 'effort' => 'low'])->assertHasErrors();

        $this->assertSame(['foreign.md' => 'OTHER RULE'], AgentFile::where('repository', 'other/app')->pluck('content', 'name')->all());
    }

    public function test_the_email_lists_only_the_tickets_the_user_may_browse(): void
    {
        config(['services.jira.url' => 'https://acme.atlassian.net']);
        Mail::fake();
        $user = $this->user();
        BitbucketUser::create(['uuid' => '{' . $user->uuid . '}', 'account_id' => 'acc:hendrik', 'nickname' => 'hendrik', 'workspaces' => ['acme'],
            'data' => ['uuid' => '{' . $user->uuid . '}', 'account_id' => 'acc:hendrik', 'nickname' => 'hendrik', 'links' => ['avatar' => ['href' => '']]]]);
        JiraProject::create(['site' => 'https://acme.atlassian.net', 'key' => 'ABC', 'account_ids' => ['acc:hendrik']]);
        JiraProject::create(['site' => 'https://acme.atlassian.net', 'key' => 'SECRET', 'account_ids' => ['acc:ann']]);
        JiraIssue::create(['site' => 'https://acme.atlassian.net', 'key' => 'ABC-1', 'summary' => 'Open work', 'status' => 'In Review', 'is_finished' => false, 'assignee' => ['accountId' => 'acc:hendrik']]);
        JiraIssue::create(['site' => 'https://acme.atlassian.net', 'key' => 'SECRET-1', 'summary' => 'Hidden work', 'status' => 'In Review', 'is_finished' => false, 'assignee' => ['accountId' => 'acc:hendrik']]);

        $this->artisan('send-emails')->assertSuccessful();

        Mail::assertSent(TicketsInReview::class, function (TicketsInReview $mail) {
            $mail->assertHasSubject('1 ticket in review waiting for you');
            $mail->assertSeeInHtml('ABC-1 Open work');
            $mail->assertDontSeeInHtml('SECRET-1');

            return true;
        });
    }

    public function test_the_sync_stores_who_may_browse_each_project_with_issues(): void
    {
        config(['services.jira' => ['url' => 'https://acme.atlassian.net', 'email' => 'bot@example.com', 'api_token' => 'test']]);
        JiraProject::create(['site' => 'https://acme.atlassian.net', 'key' => 'OLD', 'account_ids' => ['acc:ann']]);
        JiraProject::create(['site' => 'https://acme.atlassian.net', 'key' => 'KEPT', 'account_ids' => ['acc:ann']]);
        JiraProject::create(['site' => 'https://removed.atlassian.net', 'key' => 'ABC', 'account_ids' => ['acc:ann']]);
        Http::fake(fn(Request $request) => match (true) {
            !str_contains($request->url(), '/user/permission/search') => Http::response(['issues' => [
                ['key' => 'ABC-1', 'fields' => ['status' => ['name' => 'To Do']]],
                ['key' => 'KEPT-1', 'fields' => ['status' => ['name' => 'To Do']]],
                ['key' => 'XYZ-1', 'fields' => ['status' => ['name' => 'To Do']]],
            ]]),
            $request['projectKey'] === 'KEPT' => Http::response('Forbidden', 403),
            $request['projectKey'] === 'XYZ' => Http::response([]),
            (int) $request['startAt'] === 0 => Http::response([['accountId' => 'acc:hendrik'], ['accountId' => 'acc:ann']]),
            (int) $request['startAt'] === 100 => Http::response([['accountId' => 'acc:olaf']]),
            default => Http::response([]),
        });

        $sync = app(JiraSync::class);
        $issues = $sync->fetch([], null);
        $access = $sync->fetchAccess($issues, true);
        $sync->save($issues, []);
        $sync->saveAccess($issues, $access);

        $this->assertSame(
            ['ABC' => ['acc:hendrik', 'acc:ann', 'acc:olaf'], 'KEPT' => ['acc:ann'], 'XYZ' => []],
            JiraProject::orderBy('key')->get()->mapWithKeys(fn(JiraProject $project) => [$project->key => $project->account_ids])->all(),
        );
        Http::assertSent(fn(Request $request) => str_contains($request->url(), '/user/permission/search')
            && $request['permissions'] === 'BROWSE_PROJECTS' && $request['projectKey'] === 'ABC' && $request['query'] === '');
    }

    public function test_a_quick_sync_reads_only_the_projects_that_are_new(): void
    {
        config(['services.jira' => ['url' => 'https://acme.atlassian.net', 'email' => 'bot@example.com', 'api_token' => 'test']]);
        JiraProject::create(['site' => 'https://acme.atlassian.net', 'key' => 'ABC', 'account_ids' => ['acc:ann']]);
        Http::fake(fn(Request $request) => match (true) {
            !str_contains($request->url(), '/user/permission/search') => Http::response(['issues' => [
                ['key' => 'ABC-1', 'fields' => ['status' => ['name' => 'To Do']]],
                ['key' => 'NEW-1', 'fields' => ['status' => ['name' => 'To Do']]],
            ]]),
            (int) $request['startAt'] === 0 => Http::response([['accountId' => 'acc:hendrik']]),
            default => Http::response([]),
        });

        $sync = app(JiraSync::class);
        $issues = $sync->fetch([], 5);
        $access = $sync->fetchAccess($issues, false);
        $sync->save($issues, []);
        $sync->saveAccess($issues, $access);

        $this->assertSame(['ABC' => ['acc:ann'], 'NEW' => ['acc:hendrik']], JiraProject::orderBy('key')->pluck('account_ids', 'key')->all());
        Http::assertNotSent(fn(Request $request) => str_contains($request->url(), '/user/permission/search') && $request['projectKey'] === 'ABC');
    }

    public function test_the_full_sync_stores_the_workspaces_of_each_member(): void
    {
        BitbucketUser::create(['uuid' => '{gone}', 'nickname' => 'gone', 'workspaces' => ['acme'], 'data' => ['nickname' => 'gone']]);
        $sync = new class(app(\GrahamCampbell\Bitbucket\BitbucketManager::class), app(Jira::class), app(JiraSync::class)) extends Sync {
            protected function getUri(string $uri): array
            {
                return ['values' => match (true) {
                    str_starts_with($uri, '/2.0/user/workspaces') => [['workspace' => ['slug' => 'acme']], ['workspace' => ['slug' => 'other']]],
                    str_starts_with($uri, '/2.0/workspaces/acme/members') => [
                        ['user' => ['uuid' => '{hendrik}', 'account_id' => 'acc:hendrik', 'nickname' => 'hendrik']],
                        ['user' => ['uuid' => '{ann}', 'account_id' => 'acc:ann', 'nickname' => 'ann']],
                    ],
                    str_starts_with($uri, '/2.0/workspaces/other/members') => [['user' => ['uuid' => '{ann}', 'account_id' => 'acc:ann', 'nickname' => 'ann']]],
                    default => [],
                }];
            }
        };

        $sync->run(full: true);

        $this->assertSame(['{ann}' => ['acme', 'other'], '{hendrik}' => ['acme']], BitbucketUser::orderBy('uuid')->pluck('workspaces', 'uuid')->all());
        $this->assertArrayNotHasKey('workspaces', BitbucketUser::find('{ann}')->data);
    }
}
