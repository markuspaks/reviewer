<?php

namespace Tests\Feature;

use App\Mcp\Servers\ReviewerServer;
use App\Mcp\Tools\DevelopTicket;
use App\Mcp\Tools\ReviewTicket;
use App\Mcp\Tools\SelfReview;
use App\Models\AgentFile;
use App\Models\PullRequestSnapshot;
use App\Models\Setting;
use App\Services\Jira;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesUsers;
use Tests\TestCase;

/**
 * The two workflows start from a ticket: review_ticket gives all rules and the review procedure, develop_ticket the code
 * rules and the develop procedure, self_review the review rules once and a bounded loop.
 */
class McpTicketWorkflowsTest extends TestCase
{
    use CreatesUsers, RefreshDatabase;

    protected function tearDown(): void
    {
        // Settings are kept in memory between tests.
        Setting::setValue(Jira::SITES, null);
        parent::tearDown();
    }

    public function test_develop_ticket_gives_the_code_rules_of_the_passed_repositories_and_the_develop_procedure(): void
    {
        AgentFile::create(['name' => 'code-rules.md', 'kind' => 'code', 'content' => 'GLOBAL CODE RULE']);
        AgentFile::create(['name' => 'review-rules.md', 'kind' => 'review', 'content' => 'GLOBAL REVIEW RULE']);
        AgentFile::create(['repository' => 'acme/api', 'name' => 'tests.md', 'kind' => 'code', 'content' => 'API TEST RULE']);
        AgentFile::create(['repository' => 'acme/api', 'name' => 'review-tests.md', 'kind' => 'review', 'content' => 'API REVIEW RULE']);
        AgentFile::create(['repository' => 'acme/ui', 'name' => 'notes.md', 'kind' => 'code', 'content' => 'UI NOTE FOR EVERYONE']);
        AgentFile::create(['repository' => 'acme/other', 'name' => 'code-rules.md', 'kind' => 'code', 'content' => 'OTHER CODE RULE']);

        ReviewerServer::actingAs($this->withAccess($this->user(), ['acme']))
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

        ReviewerServer::actingAs($this->withAccess($this->user(), ['acme']))
            ->tool(DevelopTicket::class, ['ticket' => 'ABC-123'])
            ->assertOk()
            ->assertSee(["Taken from the ticket's open pull requests: acme/api.", 'API CODE RULE', 'acme/api #7: ABC-123 Add the thing']);
    }

    public function test_develop_ticket_names_pull_requests_in_repositories_that_were_not_passed(): void
    {
        $this->pullRequest('acme/ui', 3, 'ABC-123');

        ReviewerServer::actingAs($this->withAccess($this->user(), ['acme']))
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
        $server = ReviewerServer::actingAs($this->withAccess($this->user(), ['acme']));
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
        $server = ReviewerServer::actingAs($this->withAccess($this->user(), ['acme']));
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

        ReviewerServer::actingAs($this->withAccess($this->user(), ['acme']))
            ->tool(ReviewTicket::class, ['ticket' => 'https://jira.example.com/browse/ABC-123'])
            ->assertOk()
            ->assertSee(['# Ticket ABC-123', 'acme/api #7: ABC-123 Add the thing', 'GLOBAL CODE RULE', 'API REVIEW RULE', '## How to review', 'add_review_comment'])
            ->assertDontSee(['UI REVIEW RULE', '## How to develop']);
    }

    public function test_develop_ticket_sends_every_attachment_of_the_ticket_after_the_text(): void
    {
        config(['services.jira' => ['url' => 'https://jira.example.com', 'email' => 'bot@example.com', 'api_token' => 'token']]);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
        $zip = "PK\x03\x04\x00\xff\xfe";
        Http::fake([
            'jira.example.com/rest/api/3/issue/ABC-123*' => Http::response(['fields' => [
                'summary' => 'Sending fails',
                'description' => ['type' => 'doc', 'content' => [
                    ['type' => 'mediaSingle', 'content' => [['type' => 'media', 'attrs' => ['alt' => 'error.png']]]],
                ]],
                'attachment' => [
                    ['id' => '501', 'filename' => 'error.png', 'mimeType' => 'image/png', 'size' => 2048],
                    ['id' => '502', 'filename' => 'server.log', 'mimeType' => 'text/plain', 'size' => 100],
                    ['id' => '503', 'filename' => 'dump.zip', 'mimeType' => 'application/zip', 'size' => 4096],
                    ['id' => '504', 'filename' => 'gone.pdf', 'mimeType' => 'application/pdf', 'size' => 4096],
                ],
            ]]),
            'jira.example.com/rest/api/3/attachment/content/501' => Http::response($png),
            'jira.example.com/rest/api/3/attachment/content/502' => Http::response('LOG LINE OF THE SERVER'),
            'jira.example.com/rest/api/3/attachment/content/503' => Http::response($zip),
            'jira.example.com/rest/api/3/attachment/content/504' => Http::response('', 404),
        ]);

        $response = ReviewerServer::actingAs($this->withAccess($this->user(), ['acme'], ['https://jira.example.com' => ['ABC']]))
            ->tool(DevelopTicket::class, ['ticket' => 'ABC-123', 'repositories' => ['acme/api']]);

        $response->assertOk()->assertSee(['[attachment: error.png]', '- error.png (image/png, 2 KB)', '- dump.zip (application/zip, 4 KB)',
            'Attachment error.png:', base64_encode($png), 'Attachment server.log:', 'LOG LINE OF THE SERVER', 'Attachment dump.zip:',
            'Attachment gone.pdf could not be downloaded from Jira.']);
        $content = (fn() => $this->response->toArray()['result']['content'])->call($response);
        $this->assertContains([
            'type' => 'resource',
            'resource' => [
                'uri' => 'https://jira.example.com/rest/api/3/attachment/content/503',
                'mimeType' => 'application/zip',
                'blob' => base64_encode($zip),
            ],
        ], $content);
    }

    public function test_a_ticket_with_more_comments_than_jira_puts_in_the_issue_gives_all_of_them(): void
    {
        config(['services.jira' => ['url' => 'https://jira.example.com', 'email' => 'bot@example.com', 'api_token' => 'token']]);
        $comment = fn(string $text) => [
            'author' => ['displayName' => 'Ann'],
            'created' => '2026-12-01T10:00:00.000+0000',
            'body' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]],
        ];
        Http::fake([
            'jira.example.com/rest/api/3/issue/ABC-123/comment?startAt=0&*' => Http::response([
                'startAt' => 0, 'maxResults' => 2, 'total' => 3, 'comments' => [$comment('OLDEST COMMENT'), $comment('MIDDLE COMMENT')],
            ]),
            'jira.example.com/rest/api/3/issue/ABC-123/comment?startAt=2&*' => Http::response([
                'startAt' => 2, 'maxResults' => 2, 'total' => 3, 'comments' => [$comment('LATEST COMMENT')],
            ]),
            'jira.example.com/rest/api/3/issue/ABC-123?*' => Http::response(['fields' => [
                'summary' => 'Sending fails',
                'comment' => ['startAt' => 0, 'maxResults' => 1, 'total' => 3, 'comments' => [$comment('LATEST COMMENT')]],
            ]]),
        ]);

        ReviewerServer::actingAs($this->withAccess($this->user(), ['acme'], ['https://jira.example.com' => ['ABC']]))
            ->tool(ReviewTicket::class, ['ticket' => 'ABC-123'])
            ->assertOk()
            ->assertSee(['## Ticket comments (3)', 'OLDEST COMMENT', 'MIDDLE COMMENT', 'LATEST COMMENT']);
        Http::assertSentCount(3);
    }

    public function test_a_ticket_link_gives_that_sites_ticket_when_two_sites_have_the_same_number(): void
    {
        config(['services.jira' => ['url' => 'https://acme.example.com', 'email' => 'bot@example.com', 'api_token' => 'token']]);
        Setting::setValue(Jira::SITES, json_encode(['other' => 'https://other-1.example.com']));
        $this->pullRequest('acme/api', 7, 'ABC-123');
        $this->pullRequest('other/app', 8, 'ABC-123');
        Http::fake([
            'acme.example.com/*' => Http::response(['fields' => ['summary' => 'ACME TICKET']]),
            'other-1.example.com/*' => Http::response(['fields' => ['summary' => 'OTHER TICKET']]),
        ]);
        $server = ReviewerServer::actingAs($this->withAccess($this->user(), ['acme', 'other'], ['https://acme.example.com' => ['ABC'], 'https://other-1.example.com' => ['ABC']]));

        $server->tool(DevelopTicket::class, ['ticket' => 'https://other-1.example.com/browse/ABC-123'])
            ->assertOk()
            ->assertSee(['OTHER TICKET', 'other/app #8', 'self_review with ticket "https://other-1.example.com/browse/ABC-123"'])
            ->assertDontSee(['ACME TICKET', 'acme/api']);
        $server->tool(ReviewTicket::class, ['ticket' => 'https://acme.example.com/browse/ABC-123'])
            ->assertOk()->assertSee(['ACME TICKET', 'acme/api #7'])->assertDontSee(['OTHER TICKET', 'other/app']);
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
