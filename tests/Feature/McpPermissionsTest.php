<?php

namespace Tests\Feature;

use App\Auth\Role;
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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Testing\TestListResponse;
use Tests\Concerns\CreatesUsers;
use Tests\TestCase;

/**
 * An MCP token acts as its user: the agent sees and may call the tools whose permission the user's roles hold, the
 * same permissions as the matching actions in the UI.
 */
class McpPermissionsTest extends TestCase
{
    use CreatesUsers, RefreshDatabase;

    protected const ALL_TOOLS = [
        ReviewTicket::class, DevelopTicket::class, SelfReview::class, GetPullRequest::class, GetPullRequestDiff::class,
        GetPullRequestComments::class, GetPreviousComments::class, AddReviewComment::class, EditReviewComment::class,
        DeleteReviewComments::class, ResolveCommentThread::class, AddTicketComment::class, ListAgentFiles::class, SaveAgentFile::class,
    ];

    /** The get_pull_request* tools read an open pull request, like the review page: one permission. */
    protected const READ = [GetPullRequest::class, GetPullRequestDiff::class, GetPullRequestComments::class];

    public function test_each_role_sees_only_its_tools(): void
    {
        $this->assertTools([Role::DEVELOPER], [DevelopTicket::class, SelfReview::class, AddTicketComment::class, ...self::READ]);
        $this->assertTools([Role::REVIEWER], [ReviewTicket::class, GetPreviousComments::class, AddReviewComment::class, EditReviewComment::class,
            DeleteReviewComments::class, ResolveCommentThread::class, AddTicketComment::class, ListAgentFiles::class, ...self::READ]);
        $this->assertTools([Role::CODE_RULES_MANAGER], [GetPreviousComments::class, ListAgentFiles::class, SaveAgentFile::class]);
        $this->assertTools([Role::REVIEW_RULES_MANAGER], [GetPreviousComments::class, ListAgentFiles::class, SaveAgentFile::class]);
        $this->assertTools([Role::CONFIGURATION_MANAGER], []);
        $this->assertTools(Role::ALL, self::ALL_TOOLS);
    }

    public function test_a_hidden_tool_is_unknown_to_the_server_and_refused_when_called_directly(): void
    {
        // The server leaves tools out for the user, so an agent calling one anyway gets "not found".
        ReviewerServer::actingAs($this->user([Role::DEVELOPER]))
            ->tool(AddReviewComment::class, ['repository' => 'acme/api', 'pull_request_id' => 7, 'content' => 'x', 'model' => 'M', 'effort' => 'low'])
            ->assertHasErrors(['Tool [add_review_comment] not found.']);

        // The tools check again themselves, naming the missing permission.
        $this->actingAs($this->user([Role::REVIEWER], 'rev@example.com', 'Rob'));
        $response = app(DevelopTicket::class)->handle(new Request(['ticket' => 'ABC-123', 'repositories' => ['acme/api']]));
        $this->assertTrue($response->isError());
        $this->assertSame('Your Reviewer login (Rob) lacks the "tickets.develop" permission for develop_ticket. '
            . 'A configuration manager assigns roles on ' . url('configuration') . '#users', (string) $response->content());

        $this->actingAs($this->user([Role::CONFIGURATION_MANAGER], 'admin@example.com'));
        $response = app(ListAgentFiles::class)->handle(new Request([]));
        $this->assertTrue($response->isError());
        $this->assertStringContainsString('lacks the "agent-files.view" permission for list_agent_files', (string) $response->content());

        $response = app(SelfReview::class)->handle(new Request(['ticket' => 'ABC-123', 'repositories' => ['acme/api'], 'round' => 1]));
        $this->assertStringContainsString('lacks the "tickets.self-review" permission for self_review', (string) $response->content());
    }

    public function test_save_agent_file_needs_the_permission_of_the_files_kind(): void
    {
        $codeManager = $this->user([Role::CODE_RULES_MANAGER]);
        $reviewManager = $this->user([Role::REVIEW_RULES_MANAGER], 'rev@example.com');
        $arguments = ['content' => 'RULE', 'model' => 'M', 'effort' => 'low'];

        ReviewerServer::actingAs($codeManager)->tool(SaveAgentFile::class, ['name' => 'code.md', 'kind' => 'code'] + $arguments)->assertOk();
        ReviewerServer::actingAs($codeManager)->tool(SaveAgentFile::class, ['name' => 'review.md', 'kind' => 'review'] + $arguments)
            ->assertHasErrors(['lacks the "review-rules.manage" permission for save_agent_file']);
        // Without a kind, the name decides, and so which permission is needed.
        ReviewerServer::actingAs($codeManager)->tool(SaveAgentFile::class, ['name' => 'review-tests.md'] + $arguments)
            ->assertHasErrors(['lacks the "review-rules.manage" permission']);
        ReviewerServer::actingAs($reviewManager)->tool(SaveAgentFile::class, ['name' => 'review-tests.md'] + $arguments)->assertOk();

        ReviewerServer::actingAs($reviewManager)->tool(SaveAgentFile::class, ['name' => 'code.md', 'kind' => 'review', 'mode' => 'replace'] + $arguments)
            ->assertHasErrors(['lacks the "code-rules.manage" permission']);
        ReviewerServer::actingAs($codeManager)->tool(SaveAgentFile::class, ['name' => 'code.md', 'kind' => 'review', 'mode' => 'replace'] + $arguments)
            ->assertHasErrors(['lacks the "review-rules.manage" permission']);
        $this->assertSame('code', AgentFile::where('name', 'code.md')->value('kind'));
        ReviewerServer::actingAs($this->user(Role::ALL, 'both@example.com'))
            ->tool(SaveAgentFile::class, ['name' => 'code.md', 'kind' => 'review', 'mode' => 'replace'] + $arguments)->assertOk();
        $this->assertSame('review', AgentFile::where('name', 'code.md')->value('kind'));
    }

    protected function assertTools(array $roles, array $registered): void
    {
        static $n = 0;
        TestListResponse::macro('names', fn() => Arr::pluck($this->items, 'name'));
        $names = fn(array $classes) => collect($classes)->map(fn(string $class) => app($class)->name())->sort()->values()->all();

        $listed = ReviewerServer::actingAs($this->user($roles, 'user' . ++$n . '@example.com'))->tools()->names();
        sort($listed);

        $this->assertSame($names($registered), $listed, 'tools of ' . implode(', ', $roles));
    }
}
