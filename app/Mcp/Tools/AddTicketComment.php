<?php

namespace App\Mcp\Tools;

use App\Auth\Permission;
use App\Mcp\Tools\Concerns\RequiresPermission;
use App\Support\MarkdownToAdf;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;

#[Description(<<<'TEXT'
    Add a comment to a Jira ticket. Unlike review comments it is posted to Jira at once, by Reviewer's Jira account, with
    the user's name and your model name under it; it can't be edited or deleted here. Use it only when the user asks for
    a comment on the ticket. Visibility matters in service projects: an "internal" comment is seen by the team only, a
    "public" one is shown (and usually emailed) to the customer who reported the ticket. Choose "public" only when the
    user asked for a public comment or a reply to the customer; in other projects every comment is seen by all who see
    the ticket. Write in Markdown.
    TEXT)]
class AddTicketComment extends TicketTool
{
    use RequiresPermission;

    protected string $permission = Permission::TICKETS_COMMENT;

    protected string $name = 'add_ticket_comment';

    public function handle(Request $request): Response
    {
        if ($denied = $this->denied($request)) {
            return $denied;
        }

        $data = $request->validate(self::ticketRules() + [
            'content' => ['required', 'string', 'max:32000'],
            'visibility' => ['required', 'in:internal,public'],
            ...AddReviewComment::authorRules(),
        ], AddReviewComment::authorMessages() + [
            'visibility.required' => 'Pass the visibility: "internal" (team only) or "public" (shown to the customer in a service project).',
            'visibility.in' => 'The visibility is "internal" or "public".',
        ]);
        $key = $this->issueKey($request);
        if ($key instanceof Response) {
            return $key;
        }
        if (!$this->jira->isConfigured()) {
            return Response::error("Jira isn't set up in Reviewer, so the comment can't be added.");
        }

        $author = $request->user()->name . ', with ' . AddReviewComment::authorName($data['model'], $data['effort']);
        $body = MarkdownToAdf::convert($data['content']);
        $body['content'][] = ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => "— $author", 'marks' => [['type' => 'em']]]]];

        $errors = [];
        foreach ($this->sites(self::workspacesOf(self::repositoriesOf($this->snapshots($key)))) as $site) {
            try {
                $comment = $this->jira->addComment($key, $body, $data['visibility'] === 'internal', $site);
            } catch (RequestException|ConnectionException $e) {
                $errors[] = "$site: " . ($e instanceof RequestException
                    ? 'HTTP ' . $e->response->status() . ' ' . implode(' ', $e->response->json('errorMessages') ?? [])
                    : $e->getMessage());
                continue;
            }
            if ($comment !== null) {
                return Response::text("Added the {$data['visibility']} comment to $key, by $author: "
                    . "$site/browse/" . rawurlencode($key) . '?focusedCommentId=' . rawurlencode((string) ($comment['id'] ?? '')));
            }
        }

        return Response::error($errors
            ? "The comment wasn't added to $key. " . implode('; ', array_map('trim', $errors))
            : "Ticket $key wasn't found in Jira (or Reviewer's Jira account can't see it), so the comment wasn't added.");
    }

    public function schema(JsonSchema $schema): array
    {
        return self::ticketSchema($schema) + [
            'content' => $schema->string()->description('The comment, in Markdown.')->required(),
            'visibility' => $schema->string()->enum(['internal', 'public'])
                ->description('"internal": the team only. "public": also the customer, in a service project.')->required(),
            ...AddReviewComment::authorSchema($schema),
        ];
    }
}
