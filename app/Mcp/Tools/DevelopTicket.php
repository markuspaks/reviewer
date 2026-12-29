<?php

namespace App\Mcp\Tools;

use App\Auth\Permission;
use App\Mcp\Tools\Concerns\RequiresPermission;
use App\Mcp\ReviewContext;
use App\Models\AgentFile;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description(<<<'TEXT'
    Start implementing a Jira ticket. Returns the ticket (summary, status, people, description, comments), its open pull
    requests if it already has some, the team's code rules (global ones plus those of the given repositories) and the
    develop procedure: implement the ticket, then check your changes with self_review and fix what it finds until a round
    finds nothing, then push and open the pull request. Pass the repositories you have checked out for the ticket
    (workspace/repository, from each checkout's Bitbucket remote); without them, the repositories of the ticket's open pull
    requests are used. To review a ticket's pull requests instead, use review_ticket.
    TEXT)]
class DevelopTicket extends TicketTool
{
    use RequiresPermission;

    protected string $permission = Permission::TICKETS_DEVELOP;

    protected string $name = 'develop_ticket';

    public function handle(Request $request): Response|ResponseFactory
    {
        if ($denied = $this->denied($request)) {
            return $denied;
        }

        $data = $request->validate(self::ticketRules() + self::repositoriesRules(false), self::repositoriesMessages());
        $key = $this->issueKey($request);
        if ($key instanceof Response) {
            return $key;
        }

        $snapshots = $this->snapshots($key);
        $repositories = array_values($data['repositories'] ?? []);
        if ($denied = $this->deniedRepository($request, ...$repositories)) {
            return $denied;
        }
        $fromPullRequests = $repositories === [];
        if ($fromPullRequests) {
            $repositories = self::repositoriesOf($snapshots);
        }
        $elsewhere = array_diff(self::repositoriesOf($snapshots), $repositories);

        $scope = "## Repositories\n\n" . match (true) {
            $repositories === [] => "None: the ticket has no open pull request and no repositories were passed. Only the global rules "
                . 'follow. Call develop_ticket again with the repositories you have checked out, as workspace/repository, to get their rules.',
            $fromPullRequests => 'Taken from the ticket\'s open pull requests: ' . implode(', ', $repositories)
                . '. Pass the repositories you have checked out if they differ.',
            default => 'You develop in: ' . implode(', ', $repositories) . '.',
        };
        if ($elsewhere) {
            $scope .= "\n\nThe ticket also has open pull requests in " . implode(', ', $elsewhere) . ', which you did not pass: '
                . 'their changes are part of the ticket, so read them (get_pull_request_diff) before changing what they use.';
        }

        return $this->answer(implode("\n\n", [
            $this->ticket($key, self::workspacesOf($repositories)),
            $this->pullRequests($snapshots, $key, $request->user()->uuid),
            $scope,
            ReviewContext::files($repositories, AgentFile::KIND_CODE),
            self::procedure($key, $repositories, $this->linkedSite ? "$this->linkedSite/browse/$key" : $key),
        ]));
    }

    /**
     * @param string[] $repositories
     * @param string $ticket what to pass to self_review: the key, or the link the ticket was given as
     */
    public static function procedure(string $key, array $repositories, string $ticket): string
    {
        $list = $repositories ? '["' . implode('", "', $repositories) . '"]' : '[the repositories you develop in]';
        $rounds = SelfReview::MAX_ROUNDS;

        return <<<TEXT
            ## How to develop

            1. Implement the ticket and nothing else: every changed file and line addresses a requirement of the ticket.
               Follow the code rules above in every repository you change. Where the ticket already has an open pull request
               in a repository, continue on that pull request's branch; otherwise branch from the destination branch and put
               $key in the branch name. A change in one repository usually has a counterpart in the others (an API and its
               consumer, a column and its form): make the complete change across all of them.
            2. Run the repository's tests and fix what fails.
            3. Call self_review with ticket "$ticket", repositories $list and round 1. It returns the team's review rules and
               the self-review procedure. If your client can run a subagent, run the self-review in a fresh one: give it the
               self_review answer and let it read the diffs itself. A reviewer without the author's assumptions finds more.
            4. Fix every finding of the round, run the tests again, and call self_review with the next round number.
               Repeat until a round finds nothing or self_review says to stop (after $rounds rounds).
            5. Commit, push each repository and open its pull request with $key in the title, mentioning the pull requests in
               the other repositories. Report what you changed, how many self-review rounds it took and anything left open.

            Don't use add_review_comment, edit_review_comment, delete_review_comments or resolve_comment_thread while developing:
            they are for reviewing other people's pull requests. Fix your own findings in the code instead.
            TEXT;
    }

    public function schema(JsonSchema $schema): array
    {
        return self::ticketSchema($schema) + self::repositoriesSchema($schema,
            'The repositories you have checked out for this ticket, as workspace/repository (e.g. ["acme/api", "acme/ui"]). '
            . 'Omit to use the repositories of the ticket\'s open pull requests.', false);
    }
}
