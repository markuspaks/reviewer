<?php

namespace App\Mcp\Tools;

use App\Auth\Permission;
use App\Mcp\Tools\Concerns\RequiresPermission;
use App\Mcp\ReviewContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description(<<<'TEXT'
    Start reviewing a Jira ticket's pull requests. Returns the ticket (summary, status, people, description, comments),
    all its open pull requests in Bitbucket (repository, id, branches, reviewers, pipeline, description), the team's rules
    (global ones plus those of each repository with a pull request) and the review procedure to follow. Then read each
    pull request's diff with get_pull_request_diff and its comments with get_pull_request_comments. To implement a ticket
    instead of reviewing it, use develop_ticket.
    TEXT)]
class ReviewTicket extends TicketTool
{
    use RequiresPermission;

    protected string $permission = Permission::TICKETS_REVIEW;

    protected string $name = 'review_ticket';

    public function handle(Request $request): Response|ResponseFactory
    {
        if ($denied = $this->denied($request)) {
            return $denied;
        }

        $request->validate(self::ticketRules());
        $key = $this->issueKey($request);
        if ($key instanceof Response) {
            return $key;
        }

        $snapshots = $this->snapshots($key);
        $repositories = self::repositoriesOf($snapshots);

        return $this->answer(implode("\n\n", [
            $this->ticket($key, self::workspacesOf($repositories)),
            $this->pullRequests($snapshots, $key, $request->user()->uuid),
            ReviewContext::files($repositories),
            self::procedure(),
        ]));
    }

    public static function procedure(): string
    {
        return <<<'TEXT'
            ## How to review

            1. Read every pull request above: its changes with get_pull_request_diff and its discussion with get_pull_request_comments.
               The pull requests of one ticket belong together: a value changed in one repository has consumers in the others.
            2. Complete the analysis before adding comments: check every change against the rules above, trace consumers across
               all the ticket's pull requests, and work through the affected cases. Keep tentative findings in notes until done.
            3. Add findings with add_review_comment, on the exact file and line where possible, one issue per comment.
               Explain each issue on its own merits; don't refer to the files for agents or their names (e.g. "per review-rules.md").
               Don't call something missing because a local checkout lacks it: that checkout may be outdated or on another branch.
               Look for it in the ticket's pull requests in the other repositories, and say which one is missing it (or that none
               of the ticket's pull requests adds it); never mention the local checkout in a comment.
               Always pass your model name and reasoning effort. Comments are saved unsent; the human reviewer checks and sends them.
               To fix or withdraw your own unsent comments (listed as drafts by get_pull_request_comments), use edit_review_comment
               or delete_review_comments; the reviewer's own comments can't be changed.
            4. Resolve a thread (or reopen one) with resolve_comment_thread and the id of its first comment. Unlike comments
               this acts in Bitbucket at once, as the reviewer: do it when the reviewer asks you to, or only as the rules above allow.
            5. End with a summary: what you commented on, per pull request, and what you verified and found in order.
            TEXT;
    }

    public function schema(JsonSchema $schema): array
    {
        return self::ticketSchema($schema);
    }
}
