<?php

namespace App\Mcp\Servers;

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
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('Reviewer')]
#[Version('1.0.0')]
#[Instructions(<<<'TEXT'
    Reviewer works with the team's Jira tickets and their Bitbucket pull requests. Two workflows, each started with a ticket number:
    - Review ("review ABC-123"): call review_ticket. Its answer has the ticket, its open pull requests, the team's rules and
      the review procedure (read the diffs and comments, then add unsent comments for the human reviewer to check and send).
    - Develop ("develop ABC-123"): call develop_ticket with the repositories you have checked out. Its answer has the ticket,
      the team's code rules and the develop procedure: implement the ticket, then loop through self_review (fix, review again)
      until a round finds nothing, then push and open the pull requests.
    Follow the procedure the answer gives. Repository rules apply only to their repository. For a pull request without a
    ticket, start with get_pull_request. Always pass your model name and reasoning effort where a tool asks for them.
    To comment on the ticket itself in Jira, when asked to, use add_ticket_comment: it is posted at once, internal or public.
    To learn what the team's reviewers ask for, read get_previous_comments for a repository (pass the changed files as paths).
    When asked, turn recurring feedback into rules with save_agent_file (global, or for one repository), with a kind: "code"
    says what correct code looks like (developers follow it, reviewers check against it), "review" says how to review.
    Read the existing files with list_agent_files first and don't duplicate them.
    The tools you see are those the token's owner may use (their roles in Reviewer); a missing tool means they lack the
    permission, so don't look for it elsewhere: tell them, and a configuration manager can change their roles.
    TEXT)]
class ReviewerServer extends Server
{
    protected array $tools = [
        ReviewTicket::class,
        DevelopTicket::class,
        SelfReview::class,
        GetPullRequest::class,
        GetPullRequestDiff::class,
        GetPullRequestComments::class,
        GetPreviousComments::class,
        AddReviewComment::class,
        EditReviewComment::class,
        DeleteReviewComments::class,
        ResolveCommentThread::class,
        AddTicketComment::class,
        ListAgentFiles::class,
        SaveAgentFile::class,
    ];
}
