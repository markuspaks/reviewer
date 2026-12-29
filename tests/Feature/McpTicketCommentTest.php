<?php

namespace Tests\Feature;

use App\Mcp\Servers\ReviewerServer;
use App\Mcp\Tools\AddTicketComment;
use App\Models\Setting;
use App\Services\Jira;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesUsers;
use Tests\TestCase;

/**
 * add_ticket_comment posts a comment to the Jira ticket at once, internal or public, signed with the user and the model.
 */
class McpTicketCommentTest extends TestCase
{
    use CreatesUsers, RefreshDatabase;

    protected function tearDown(): void
    {
        // Settings are kept in memory between tests.
        Setting::setValue(Jira::SITES, null);
        parent::tearDown();
    }

    public function test_an_internal_comment_is_posted_as_rich_text_hidden_from_the_customer_and_signed(): void
    {
        config(['services.jira' => ['url' => 'https://jira.example.com', 'email' => 'bot@example.com', 'api_token' => 'token']]);
        Http::fake(['jira.example.com/rest/api/3/issue/ABC-123/comment' => Http::response(['id' => '10042'], 201)]);

        ReviewerServer::actingAs($this->withAccess($this->user(), [], ['https://jira.example.com' => ['ABC']]))
            ->tool(AddTicketComment::class, ['ticket' => 'ABC-123', 'content' => "Fixed in **v2**.\n\n- see `Mailer`", 'visibility' => 'internal', 'model' => 'Claude Opus 5.5', 'effort' => 'high'])
            ->assertOk()
            ->assertSee('Added the internal comment to ABC-123, by Jane, with Claude Opus 5.5 (high effort): https://jira.example.com/browse/ABC-123?focusedCommentId=10042');

        Http::assertSent(fn(Request $request) => $request->method() === 'POST' && $request->data() === [
            'body' => ['type' => 'doc', 'version' => 1, 'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'text' => 'Fixed in '],
                    ['type' => 'text', 'text' => 'v2', 'marks' => [['type' => 'strong']]],
                    ['type' => 'text', 'text' => '.'],
                ]],
                ['type' => 'bulletList', 'content' => [['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'text' => 'see '],
                    ['type' => 'text', 'text' => 'Mailer', 'marks' => [['type' => 'code']]],
                ]]]]]],
                ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => '— Jane, with Claude Opus 5.5 (high effort)', 'marks' => [['type' => 'em']]]]],
            ]],
            'properties' => [['key' => 'sd.public.comment', 'value' => ['internal' => true]]],
        ]);
    }

    public function test_a_public_comment_is_posted_as_shown_to_the_customer(): void
    {
        config(['services.jira' => ['url' => 'https://jira.example.com', 'email' => 'bot@example.com', 'api_token' => 'token']]);
        Http::fake(['jira.example.com/rest/api/3/issue/ABC-123/comment' => Http::response(['id' => '10043'], 201)]);

        ReviewerServer::actingAs($this->withAccess($this->user(), [], ['https://jira.example.com' => ['ABC']]))
            ->tool(AddTicketComment::class, ['ticket' => 'ABC-123', 'content' => 'The fix is released.', 'visibility' => 'public', 'model' => 'M', 'effort' => 'low'])
            ->assertOk()
            ->assertSee('Added the public comment to ABC-123');

        Http::assertSent(fn(Request $request) => $request['properties'] === [['key' => 'sd.public.comment', 'value' => ['internal' => false]]]);
    }

    public function test_a_comment_needs_a_visibility(): void
    {
        config(['services.jira' => ['url' => 'https://jira.example.com', 'email' => 'bot@example.com', 'api_token' => 'token']]);
        Http::fake();

        ReviewerServer::actingAs($this->user())
            ->tool(AddTicketComment::class, ['ticket' => 'ABC-123', 'content' => 'Hello', 'model' => 'M', 'effort' => 'low'])
            ->assertHasErrors(['Pass the visibility: "internal" (team only) or "public" (shown to the customer in a service project).']);
        Http::assertNothingSent();
    }

    public function test_a_ticket_link_posts_the_comment_to_that_site_only(): void
    {
        config(['services.jira' => ['url' => 'https://acme.example.com', 'email' => 'bot@example.com', 'api_token' => 'token']]);
        Setting::setValue(Jira::SITES, json_encode(['other' => 'https://other-1.example.com']));
        Http::fake(['other-1.example.com/*' => Http::response(['id' => '7'], 201)]);

        ReviewerServer::actingAs($this->withAccess($this->user(), [], ['https://other-1.example.com' => ['ABC']]))
            ->tool(AddTicketComment::class, ['ticket' => 'https://other-1.example.com/browse/ABC-123', 'content' => 'Hello', 'visibility' => 'internal', 'model' => 'M', 'effort' => 'low'])
            ->assertOk()
            ->assertSee('https://other-1.example.com/browse/ABC-123?focusedCommentId=7');
        Http::assertSentCount(1);
    }

    public function test_a_ticket_that_jira_doesnt_have_or_refuses_gives_an_error(): void
    {
        config(['services.jira' => ['url' => 'https://jira.example.com', 'email' => 'bot@example.com', 'api_token' => 'token']]);
        Http::fake([
            'jira.example.com/rest/api/3/issue/ABC-404/comment' => Http::response([], 404),
            'jira.example.com/rest/api/3/issue/ABC-400/comment' => Http::response(['errorMessages' => ['Comment body is not valid!']], 400),
        ]);
        $server = ReviewerServer::actingAs($this->withAccess($this->user(), [], ['https://jira.example.com' => ['ABC']]));

        $server->tool(AddTicketComment::class, ['ticket' => 'ABC-404', 'content' => 'Hello', 'visibility' => 'internal', 'model' => 'M', 'effort' => 'low'])
            ->assertHasErrors(["Ticket ABC-404 wasn't found in Jira (or Reviewer's Jira account can't see it), so the comment wasn't added."]);
        $server->tool(AddTicketComment::class, ['ticket' => 'ABC-400', 'content' => 'Hello', 'visibility' => 'internal', 'model' => 'M', 'effort' => 'low'])
            ->assertHasErrors(["The comment wasn't added to ABC-400. https://jira.example.com: HTTP 400 Comment body is not valid!"]);
    }
}
