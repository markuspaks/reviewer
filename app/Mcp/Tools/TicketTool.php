<?php

namespace App\Mcp\Tools;

use App\Auth\Access;
use App\Mcp\FileResponse;
use App\Mcp\ReviewContext;
use App\Models\AgentFile;
use App\Models\JiraIssue;
use App\Models\PullRequestSnapshot;
use App\Services\Jira;
use App\Support\AdfToMarkdown;
use App\Support\ImageFit;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

abstract class TicketTool extends Tool
{
    /** Most repositories in one call. */
    protected const MAX_REPOSITORIES = 10;

    /** @var array<int, array> the ticket's attachments (Jira's id, filename, mimeType) to send with the answer, set by ticket() */
    protected array $attachments = [];

    /** The Jira site the ticket was read from, set by ticket(). */
    protected ?string $site = null;

    /** The Jira site of the link the ticket was given as, set by issueKey(); null when only its number was given. */
    protected ?string $linkedSite = null;

    /** What the user has access to, set by issueKey(). */
    protected ?Access $access = null;

    /** The Jira sites on which the user may browse the ticket's project, set by issueKey(); null when Jira isn't set up. */
    protected ?array $allowedSites = null;

    public function __construct(protected Jira $jira)
    {
    }

    protected static function ticketRules(): array
    {
        return ['ticket' => ['required', 'string', 'max:500']];
    }

    protected static function repositoriesRules(bool $required): array
    {
        return [
            'repositories' => [$required ? 'required' : 'nullable', 'array', 'min:1', 'max:' . self::MAX_REPOSITORIES],
            'repositories.*' => ['string', 'distinct', ...array_diff(AgentFile::rules(null)['repository'], ['nullable'])],
        ];
    }

    protected static function repositoriesMessages(): array
    {
        return [
            'repositories.*.regex' => 'Each repository is workspace/repository, e.g. "acme/api" (the Bitbucket remote of your checkout).',
            'repositories.required' => 'Pass the repositories you have checked out for this ticket, as workspace/repository.',
        ];
    }

    protected static function ticketSchema(JsonSchema $schema): array
    {
        return ['ticket' => $schema->string()->description('Jira ticket number, such as ABC-123 or its Jira link. Pass the link when you have it: two Jira sites can have the same number.')->required()];
    }

    protected static function repositoriesSchema(JsonSchema $schema, string $description, bool $required): array
    {
        $type = $schema->array()->items($schema->string())->description($description);

        return ['repositories' => $required ? $type->required() : $type];
    }

    protected function issueKey(Request $request): string|Response
    {
        $ticket = trim((string) $request->get('ticket'));
        $this->linkedSite = $this->jira->findSiteUrl($ticket);
        // Without the site, whose name can look like a key (team-1.atlassian.net).
        $key = Jira::findIssueKey(strtoupper($this->linkedSite !== null ? str_ireplace($this->linkedSite, '', $ticket) : $ticket));

        if ($key === null) {
            return Response::error('No ticket number found in "' . $request->get('ticket') . '". Use a Jira key such as ABC-123.');
        }

        // The ticket is given only from the sites where the user's Atlassian account may browse its project.
        $this->access = $request->user()->access();
        $this->allowedSites = null;
        if ($this->jira->isConfigured()) {
            $sites = $this->linkedSite !== null ? [$this->linkedSite] : $this->jira->siteUrls();
            $this->allowedSites = array_values(array_filter($sites, fn(string $site) => $this->access->canSeeTicket($site, $key)));
            if ($this->allowedSites === []) {
                return Response::error($this->access->ticketRefusal($key, $sites));
            }
        }

        return $key;
    }

    /** @return Collection<int, PullRequestSnapshot> the ticket's open pull requests */
    protected function snapshots(string $key): Collection
    {
        return PullRequestSnapshot::where('jira_issue_key', $key)->orderBy('repository')->orderBy('pull_request_id')->get()
            ->filter(fn(PullRequestSnapshot $s) => $this->linkedSite === null
                || $this->jira->siteUrl(explode('/', $s->repository, 2)[0]) === $this->linkedSite)
            // Only the pull requests of the workspaces the user is a member of.
            ->filter(fn(PullRequestSnapshot $s) => $this->access === null || $this->access->canSeeRepository($s->repository))
            ->values();
    }

    /** @return string[] workspace/repository of each of the pull requests */
    protected static function repositoriesOf(Collection $snapshots): array
    {
        return $snapshots->pluck('repository')->unique()->values()->all();
    }

    protected function pullRequests(Collection $snapshots, string $key, string $userUuid): string
    {
        return "## Open pull requests (" . $snapshots->count() . ")\n\n" . ($snapshots->isEmpty()
            ? "No open pull requests mention $key in their title or branch."
            : $snapshots->map(fn(PullRequestSnapshot $s) => ReviewContext::pullRequest($s, $userUuid))->implode("\n\n"));
    }

    /**
     * @param string[] $workspaces workspaces of the ticket's pull requests; their Jira sites are tried first, then the others.
     *                             A ticket given as a link is only read from the link's site
     */
    protected function ticket(string $key, array $workspaces): string
    {
        $sites = $this->sites($workspaces);

        if (!$this->jira->isConfigured()) {
            return "# Ticket $key\n\n" . $this->localSummary($key, $sites) . "\n\n(Jira isn't set up in Reviewer, so only the synced summary is shown.)";
        }

        $issue = null;
        $site = $sites[0] ?? null;
        $errors = [];
        foreach ($sites as $candidate) {
            try {
                $issue = $this->jira->fetchIssueDetails($key, $candidate);
            } catch (RequestException|ConnectionException $e) {
                $errors[] = "$candidate: " . ($e instanceof RequestException ? 'HTTP ' . $e->response->status() : $e->getMessage());
                continue;
            }
            if ($issue !== null) {
                $site = $candidate;
                break;
            }
        }
        $heading = "# Ticket $key" . ($site ? " ($site/browse/" . rawurlencode($key) . ')' : '');

        if ($issue === null) {
            return "$heading\n\n" . $this->localSummary($key, $sites) . "\n\n"
                . ($errors
                    ? "(Couldn't read the ticket from Jira: " . implode('; ', $errors) . ')'
                    : "(No Jira site has ticket $key, or the Reviewer Jira account can't see it. Tried: " . implode(', ', $sites)
                        . '. A workspace\'s Jira site is set on the Reviewer Configuration page.)');
        }

        $f = $issue['fields'] ?? [];
        $name = fn(?array $person) => $person['displayName'] ?? 'nobody';
        $lines = [
            $heading,
            '',
            '**' . ($f['summary'] ?? '') . '**',
            '',
            '- type: ' . ($f['issuetype']['name'] ?? '?') . ', status: ' . ($f['status']['name'] ?? '?') . ', priority: ' . ($f['priority']['name'] ?? '?'),
            '- assignee: ' . $name($f['assignee'] ?? null) . ', reporter: ' . $name($f['reporter'] ?? null),
        ];
        if (!empty($f['labels'])) {
            $lines[] = '- labels: ' . implode(', ', $f['labels']);
        }
        if (!empty($f['components'])) {
            $lines[] = '- components: ' . implode(', ', array_column($f['components'], 'name'));
        }
        if (!empty($f['fixVersions'])) {
            $lines[] = '- fix versions: ' . implode(', ', array_column($f['fixVersions'], 'name'));
        }
        if (isset($f['parent'])) {
            $lines[] = "- parent: {$f['parent']['key']} " . ($f['parent']['fields']['summary'] ?? '');
        }
        foreach ($f['subtasks'] ?? [] as $subtask) {
            $lines[] = "- subtask: {$subtask['key']} " . ($subtask['fields']['summary'] ?? '') . ' [' . ($subtask['fields']['status']['name'] ?? '') . ']';
        }
        foreach ($f['issuelinks'] ?? [] as $link) {
            $other = $link['outwardIssue'] ?? $link['inwardIssue'] ?? null;
            $verb = isset($link['outwardIssue']) ? ($link['type']['outward'] ?? 'relates to') : ($link['type']['inward'] ?? 'relates to');
            if ($other) {
                $lines[] = "- $verb {$other['key']} " . ($other['fields']['summary'] ?? '');
            }
        }
        $lines[] = '- created ' . Carbon::parse($f['created'] ?? 'now')->toDateString() . ', updated ' . Carbon::parse($f['updated'] ?? 'now')->toDateString();
        $lines[] = '';
        $lines[] = '## Description';
        $lines[] = '';
        $lines[] = AdfToMarkdown::convert($f['description'] ?? null) ?: '(none)';

        $comments = $f['comment']['comments'] ?? [];
        if ($comments) {
            $lines[] = '';
            $lines[] = '## Ticket comments (' . count($comments) . ')';
            foreach ($comments as $comment) {
                $lines[] = '';
                $lines[] = '**' . $name($comment['author'] ?? null) . '**, ' . Carbon::parse($comment['created'])->toDateTimeString() . ':';
                $lines[] = AdfToMarkdown::convert($comment['body'] ?? null);
            }
        }

        $this->site = $site;
        $this->attachments = $f['attachment'] ?? [];
        if ($this->attachments) {
            $lines[] = '';
            $lines[] = '## Attachments (' . count($this->attachments) . ')';
            $lines[] = '';
            $lines[] = 'Each file follows this text, after a line with its name.';
            $lines[] = '';
            foreach ($this->attachments as $attachment) {
                $lines[] = '- ' . ($attachment['filename'] ?? '?') . ' (' . ($attachment['mimeType'] ?? '?') . ', '
                    . (int) ceil(($attachment['size'] ?? 0) / 1024) . ' KB)';
            }
        }

        return implode("\n", $lines);
    }

    /**
     * The answer of a ticket tool: its text, then every attachment of the ticket after a line with its file name.
     * An image is sent as an image (scaled down to what an agent can take), a text file as text, any other file embedded.
     */
    protected function answer(string $text): Response|ResponseFactory
    {
        $responses = [Response::text($text)];
        foreach ($this->attachments as $attachment) {
            $name = $attachment['filename'] ?? '?';
            $file = $this->jira->fetchAttachment((string) $attachment['id'], $this->site);
            if ($file === null) {
                $responses[] = Response::text("Attachment $name could not be downloaded from Jira.");
                continue;
            }

            $image = ImageFit::fit($file);
            $responses[] = Response::text("Attachment $name:");
            $responses[] = match (true) {
                $image !== null => Response::image(...$image),
                mb_check_encoding($file, 'UTF-8') && !str_contains($file, "\0") => Response::text($file),
                default => FileResponse::file(
                    $file,
                    $this->site . '/rest/api/3/attachment/content/' . rawurlencode((string) $attachment['id']),
                    $attachment['mimeType'] ?? 'application/octet-stream'
                ),
            };
        }

        return count($responses) === 1 ? $responses[0] : Response::make($responses);
    }

    /** @param string[] $sites Jira sites, the ticket's most likely one first */
    protected function localSummary(string $key, array $sites): string
    {
        $issues = JiraIssue::where('key', $key)->whereIn('site', $sites)->get()->keyBy('site');
        $issue = array_find(array_map(fn(string $site) => $issues->get($site), $sites), fn(?JiraIssue $issue) => $issue !== null);

        return $issue
            ? "**{$issue->summary}**\n\n- assignee: " . ($issue->assignee['displayName'] ?? 'nobody')
            : 'Not synced yet.';
    }

    /**
     * @param string[] $workspaces
     * @return string[] the Jira sites to look for the ticket on, the most likely one first
     */
    protected function sites(array $workspaces): array
    {
        $sites = $this->linkedSite !== null
            ? [$this->linkedSite]
            : array_values(array_unique(array_filter([...array_map(fn($w) => $this->jira->siteUrl($w), $workspaces), ...$this->jira->siteUrls()])));

        return $this->allowedSites === null ? $sites : array_values(array_intersect($sites, $this->allowedSites));
    }

    /** @param string[] $workspaces */
    protected static function workspacesOf(array $repositories): array
    {
        return array_values(array_unique(array_map(fn($r) => explode('/', $r, 2)[0], $repositories)));
    }
}
