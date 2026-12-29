<?php

namespace App\Mcp\Tools;

use App\Auth\Permission;
use App\Mcp\Tools\Concerns\RequiresPermission;
use App\Mcp\ReviewContext;
use App\Models\AgentFile;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description(<<<'TEXT'
    Review your own uncommitted or unpushed changes for a ticket before opening the pull request, as the team's reviewers
    would. Returns the team's review and code rules for the given repositories (round 1 only; later rounds return the
    checklist alone, the rules still apply) and the self-review procedure: diff every repository, trace changes across the
    repositories, fix what you find. Pass all the repositories you changed for the ticket so the review covers them together,
    and the round number: 1 for the first review, then one more each time you fixed findings and review again. Rounds are
    capped; the answer says when to stop.
    TEXT)]
class SelfReview extends TicketTool
{
    use RequiresPermission;

    protected string $permission = Permission::TICKETS_SELF_REVIEW;

    protected string $name = 'self_review';

    /** Rounds after which the loop stops even when findings remain. */
    public const MAX_ROUNDS = 5;

    public function handle(Request $request): Response
    {
        if ($denied = $this->denied($request)) {
            return $denied;
        }

        $data = $request->validate(self::ticketRules() + self::repositoriesRules(true) + [
            'round' => ['nullable', 'integer', 'min:1'],
        ], self::repositoriesMessages());
        $key = $this->issueKey($request);
        if ($key instanceof Response) {
            return $key;
        }
        $repositories = array_values($data['repositories']);
        if ($denied = $this->deniedRepository($request, ...$repositories)) {
            return $denied;
        }
        $round = (int) ($data['round'] ?? 1);
        $max = self::MAX_ROUNDS;
        $list = implode(', ', $repositories);

        if ($round > $max) {
            return Response::text("# Self-review of $key: stop\n\nYou have done $max rounds for $list; that is the cap. Don't start another: "
                . 'fix what the last round found, run the tests, commit, push and open the pull requests, and list in your report '
                . 'what the last round found and whether you fixed it, so the human reviewer looks there first.');
        }

        $elsewhere = array_diff(self::repositoriesOf($this->snapshots($key)), $repositories);

        $parts = ["# Self-review of $key, round $round of at most $max\n\nRepositories: $list."];
        if ($elsewhere) {
            $parts[] = 'The ticket also has open pull requests in ' . implode(', ', $elsewhere) . ', which you did not pass. The review is '
                . 'partial without them: read their diffs (get_pull_request_diff) to trace consumers there, and say in your report that '
                . 'those repositories were not self-reviewed.';
        }
        if ($round === 1) {
            $parts[] = ReviewContext::files($repositories, AgentFile::KIND_REVIEW);
            $parts[] = ReviewContext::files($repositories, AgentFile::KIND_CODE);
        } else {
            $parts[] = 'The review and code rules from round 1 still apply in full; they are not repeated here.';
        }
        $parts[] = self::procedure($key, $repositories, $round);

        return Response::text(implode("\n\n", $parts));
    }

    /**
     * @param string[] $repositories
     */
    public static function procedure(string $key, array $repositories, int $round): string
    {
        $max = self::MAX_ROUNDS;
        $next = $round + 1;
        $several = count($repositories) > 1;
        $steps = [];

        $steps[] = $round === 1
            ? 'Diff every repository against its destination branch (e.g. `git diff $(git merge-base HEAD origin/main)`, including '
                . 'untracked files) and read the whole diff before judging any part of it.'
            : 'Diff every repository against its destination branch again. Review in full what changed since the previous round, '
                . 'and re-check every file the previous round\'s fixes touched: a fix moves or removes a guard, changes a value\'s '
                . 'source or reorders side effects, and its consumers need the same trace as the original change.';
        $steps[] = 'Apply the review rules as a reviewer of someone else\'s pull request would, to every changed file and line, '
            . 'but fix each finding in the code instead of writing a comment: the comment tools are for reviewing others\' pull requests. '
            . 'Where a rule speaks of resolving threads, re-reviews or Bitbucket, read it as how to judge the change, not as a step to perform.';
        $steps[] = "Necessity first: every changed line addresses a requirement of $key or a concrete failing scenario. "
            . 'Remove what does not, including its tests, imports and comments.';
        $steps[] = $several
            ? 'Trace across the repositories, in both directions: for every changed contract (route, request or response shape, event, '
                . 'translation key, column, configuration key, file format), find its consumers and producers in the other repositories '
                . 'you passed and check they still agree. A change in one repository without its counterpart in the other is a finding.'
            : 'Trace every changed value through all its consumers in the repository, including validation, guards, callbacks and events. '
                . 'If the change has a counterpart in another repository you did not pass, say so in your report.';
        $steps[] = 'Work through the affected cases of each change (absent/present, valid/invalid, first/later, enabled/disabled and their '
            . 'mixtures) and check tests against the test rules: isolation, inline setup, the minimum for the layer, no overlap.';
        $steps[] = 'Make a formatting pass over every added or changed line and its boundaries with the surrounding code, including tests '
            . 'and file ends.';
        $steps[] = 'Collect all findings before fixing any, then fix them all and run the tests.';
        $steps[] = $round >= $max
            ? "This is the last round. Fix what you found, then stop the loop: commit, push, open the pull requests and list in your "
                . 'report what this round found so the human reviewer looks there first.'
            : "If this round found nothing, the loop is done: commit, push and open the pull requests. Otherwise call self_review "
                . "again with round $next after fixing and testing.";

        $out = "## How to self-review (round $round)\n";
        foreach ($steps as $i => $step) {
            $out .= "\n" . ($i + 1) . ". $step";
        }

        return $out;
    }

    public function schema(JsonSchema $schema): array
    {
        return self::ticketSchema($schema) + self::repositoriesSchema($schema,
            'All the repositories you changed for the ticket, as workspace/repository (e.g. ["acme/api", "acme/ui"]), so they are reviewed together.', true) + [
            'round' => $schema->integer()->description('1 for the first self-review of this change, then one more each round. Default 1.'),
        ];
    }
}
