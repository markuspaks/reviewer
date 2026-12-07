<?php

namespace Tests\Feature;

use App\Mcp\Servers\ReviewerServer;
use App\Mcp\Tools\DevelopTicket;
use App\Mcp\Tools\ReviewTicket;
use App\Mcp\Tools\SelfReview;
use App\Models\AgentFile;
use App\Models\PullRequestSnapshot;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The two workflows start from a ticket: review_ticket gives all rules and the review procedure, develop_ticket the code
 * rules and the develop procedure, self_review the review rules once and a bounded loop.
 */
class McpTicketWorkflowsTest extends TestCase
{
    use RefreshDatabase;

    public function test_develop_ticket_gives_the_code_rules_of_the_passed_repositories_and_the_develop_procedure(): void
    {
        AgentFile::create(['name' => 'code-rules.md', 'kind' => 'code', 'content' => 'GLOBAL CODE RULE']);
        AgentFile::create(['name' => 'review-rules.md', 'kind' => 'review', 'content' => 'GLOBAL REVIEW RULE']);
        AgentFile::create(['repository' => 'acme/api', 'name' => 'tests.md', 'kind' => 'code', 'content' => 'API TEST RULE']);
        AgentFile::create(['repository' => 'acme/api', 'name' => 'review-tests.md', 'kind' => 'review', 'content' => 'API REVIEW RULE']);
        AgentFile::create(['repository' => 'acme/ui', 'name' => 'notes.md', 'kind' => 'code', 'content' => 'UI NOTE FOR EVERYONE']);
        AgentFile::create(['repository' => 'acme/other', 'name' => 'code-rules.md', 'kind' => 'code', 'content' => 'OTHER CODE RULE']);

        ReviewerServer::actingAs($this->user())
            ->tool(DevelopTicket::class, ['ticket' => 'develop ABC-123 please', 'repositories' => ['acme/api', 'acme/ui']])
            ->assertOk()
            ->assertSee(['# Ticket ABC-123', 'You develop in: acme/api, acme/ui.', 'GLOBAL CODE RULE', 'API TEST RULE', 'UI NOTE FOR EVERYONE',
                '## How to develop', 'self_review with ticket "ABC-123", repositories ["acme/api", "acme/ui"] and round 1'])
            ->assertDontSee(['GLOBAL REVIEW RULE', 'API REVIEW RULE', 'OTHER CODE RULE']);
    }

    public function test_develop_ticket_without_repositories_uses_those_of_the_tickets_pull_requests(): void
    {
        $this->pullRequest('acme/api', 7, 'ABC-123');
        AgentFile::create(['repository' => 'acme/api', 'name' => 'code-rules.md', 'kind' => 'code', 'content' => 'API CODE RULE']);

        ReviewerServer::actingAs($this->user())
            ->tool(DevelopTicket::class, ['ticket' => 'ABC-123'])
            ->assertOk()
            ->assertSee(["Taken from the ticket's open pull requests: acme/api.", 'API CODE RULE', 'acme/api #7: ABC-123 Add the thing']);
    }

    public function test_develop_ticket_names_pull_requests_in_repositories_that_were_not_passed(): void
    {
        $this->pullRequest('acme/ui', 3, 'ABC-123');

        ReviewerServer::actingAs($this->user())
            ->tool(DevelopTicket::class, ['ticket' => 'ABC-123', 'repositories' => ['acme/api']])
            ->assertOk()
            ->assertSee('The ticket also has open pull requests in acme/ui, which you did not pass');
    }

    public function test_develop_ticket_rejects_a_repository_that_is_not_workspace_slash_repository(): void
    {
        ReviewerServer::actingAs($this->user())
            ->tool(DevelopTicket::class, ['ticket' => 'ABC-123', 'repositories' => ['api']])
            ->assertHasErrors(['Each repository is workspace/repository, e.g. "acme/api" (the Bitbucket remote of your checkout).']);
    }

    public function test_self_review_round_one_gives_review_and_code_rules_and_the_next_round_only_the_checklist(): void
    {
        AgentFile::create(['name' => 'review-rules.md', 'kind' => 'review', 'content' => 'GLOBAL REVIEW RULE']);
        AgentFile::create(['name' => 'code-rules.md', 'kind' => 'code', 'content' => 'GLOBAL CODE RULE']);
        AgentFile::create(['repository' => 'acme/ui', 'name' => 'review-ui.md', 'kind' => 'review', 'content' => 'UI REVIEW RULE']);
        $server = ReviewerServer::actingAs($this->user());
        $arguments = ['ticket' => 'ABC-123', 'repositories' => ['acme/api', 'acme/ui']];

        $server->tool(SelfReview::class, $arguments + ['round' => 1])
            ->assertOk()
            ->assertSee(['round 1 of at most 5', 'GLOBAL REVIEW RULE', 'UI REVIEW RULE', 'GLOBAL CODE RULE',
                '## How to self-review (round 1)', 'Trace across the repositories', 'call self_review again with round 2']);

        $server->tool(SelfReview::class, $arguments + ['round' => 2])
            ->assertOk()
            ->assertSee(['round 2 of at most 5', 'rules from round 1 still apply', 're-check every file the previous round', 'round 3'])
            ->assertDontSee(['GLOBAL REVIEW RULE', 'GLOBAL CODE RULE']);
    }

    public function test_self_review_stops_after_the_last_round(): void
    {
        $server = ReviewerServer::actingAs($this->user());
        $arguments = ['ticket' => 'ABC-123', 'repositories' => ['acme/api']];

        $server->tool(SelfReview::class, $arguments + ['round' => 5])
            ->assertOk()
            ->assertSee('This is the last round.')
            ->assertDontSee('round 6');
        $server->tool(SelfReview::class, $arguments + ['round' => 6])
            ->assertOk()
            ->assertSee(['stop', 'You have done 5 rounds for acme/api']);
    }

    public function test_self_review_needs_the_repositories(): void
    {
        ReviewerServer::actingAs($this->user())
            ->tool(SelfReview::class, ['ticket' => 'ABC-123'])
            ->assertHasErrors(['Pass the repositories you have checked out for this ticket, as workspace/repository.']);
    }

    public function test_review_ticket_gives_all_rules_of_the_pull_requests_repositories_and_the_review_procedure(): void
    {
        $this->pullRequest('acme/api', 7, 'ABC-123');
        AgentFile::create(['name' => 'code-rules.md', 'kind' => 'code', 'content' => 'GLOBAL CODE RULE']);
        AgentFile::create(['repository' => 'acme/api', 'name' => 'review-rules.md', 'kind' => 'review', 'content' => 'API REVIEW RULE']);
        AgentFile::create(['repository' => 'acme/ui', 'name' => 'review-rules.md', 'kind' => 'review', 'content' => 'UI REVIEW RULE']);

        ReviewerServer::actingAs($this->user())
            ->tool(ReviewTicket::class, ['ticket' => 'https://jira.example.com/browse/ABC-123'])
            ->assertOk()
            ->assertSee(['# Ticket ABC-123', 'acme/api #7: ABC-123 Add the thing', 'GLOBAL CODE RULE', 'API REVIEW RULE', '## How to review', 'add_review_comment'])
            ->assertDontSee(['UI REVIEW RULE', '## How to develop']);
    }

    protected function user(): User
    {
        $user = new User(['name' => 'Jane', 'email' => 'jane@example.com']);
        $user->uuid = '0b2f1c7e-1111-4222-8333-444455556666';
        $user->save();

        return $user;
    }

    protected function pullRequest(string $repository, int $id, string $key): PullRequestSnapshot
    {
        return PullRequestSnapshot::create([
            'repository' => $repository,
            'pull_request_id' => $id,
            'jira_issue_key' => $key,
            'data' => [
                'title' => "$key Add the thing",
                'state' => 'OPEN',
                'author' => ['display_name' => 'Ann'],
                'source' => ['branch' => ['name' => "feature/$key"]],
                'destination' => ['branch' => ['name' => 'main']],
                'updated_on' => '2026-12-01T10:00:00+00:00',
            ],
            'pull_request_updated_on' => '2026-12-01 10:00:00',
        ]);
    }
}
