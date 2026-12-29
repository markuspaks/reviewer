<?php

namespace Tests\Feature;

use App\Mail\TicketsInReview;
use App\Models\BitbucketUser;
use App\Models\JiraIssue;
use App\Models\JiraProject;
use App\Models\PullRequestSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\CreatesUsers;
use Tests\TestCase;

class TicketsInReviewEmailTest extends TestCase
{
    use CreatesUsers, RefreshDatabase;

    public function test_only_assigned_tickets_in_review_are_emailed(): void
    {
        config(['services.jira.url' => 'https://acme.atlassian.net']);
        Mail::fake();
        $jane = $this->member('jane@example.com', 'jane');
        $this->member('john@example.com', 'john');
        JiraProject::create(['site' => 'https://acme.atlassian.net', 'key' => 'ABC', 'account_ids' => ['acc:jane', 'acc:john']]);
        $this->issue('ABC-1', 'In Review', 'acc:jane', 'Fix [login] | logout');
        $this->issue('ABC-2', 'In Review', 'acc:jane', 'No pull request yet');
        $this->issue('ABC-3', 'In Progress', 'acc:jane', 'Still in progress');
        $this->issue('ABC-4', 'In Progress', 'acc:john', 'Work of John');
        foreach (['ABC-1' => 1, 'ABC-3' => 3, 'ABC-4' => 4] as $key => $id) {
            PullRequestSnapshot::create([
                'repository' => 'acme/api',
                'pull_request_id' => $id,
                'data' => [
                    'id' => $id,
                    'title' => $key,
                    'author' => ['uuid' => '{ann}', 'account_id' => 'acc:ann', 'nickname' => 'ann', 'links' => ['avatar' => ['href' => 'https://example.com/ann.png']]],
                    'participants' => [],
                    'destination' => ['repository' => ['full_name' => 'acme/api']],
                    'links' => ['html' => ['href' => "https://bitbucket.org/acme/api/pull-requests/$id"]],
                    'updated_on' => '2026-12-01T10:00:00+00:00',
                ],
                'pull_request_updated_on' => '2026-12-01 10:00:00',
            ]);
        }

        $this->artisan('send-emails')->assertSuccessful();

        Mail::assertSentCount(1);
        Mail::assertSent(TicketsInReview::class, function (TicketsInReview $mail) {
            $mail->assertTo('jane@example.com');
            $mail->assertHasSubject('2 tickets in review waiting for you');
            $mail->assertSeeInHtml('<a href="https://acme.atlassian.net/browse/ABC-1"', false);
            $mail->assertSeeInHtml('ABC-1 Fix [login] | logout');
            $mail->assertSeeInHtml('<a href="https://bitbucket.org/acme/api/pull-requests/1"', false);
            $mail->assertSeeInHtml('ABC-2 No pull request yet');
            $mail->assertDontSeeInHtml('ABC-3');

            return true;
        });

        $this->actingAs($jane)->get('notifications')->assertOk()->assertSee('jane (2)')->assertSee('john (0)');
    }

    private function member(string $email, string $name)
    {
        $user = $this->user(email: $email, name: $name);
        BitbucketUser::create(['uuid' => '{' . $user->uuid . '}', 'account_id' => "acc:$name", 'nickname' => $name, 'workspaces' => ['acme'],
            'data' => ['uuid' => '{' . $user->uuid . '}', 'account_id' => "acc:$name", 'nickname' => $name, 'links' => ['avatar' => ['href' => '']]]]);

        return $user;
    }

    private function issue(string $key, string $status, string $accountId, string $summary): void
    {
        JiraIssue::create([
            'site' => 'https://acme.atlassian.net',
            'key' => $key,
            'summary' => $summary,
            'status' => $status,
            'is_finished' => false,
            'assignee' => ['accountId' => $accountId],
            'issue_updated_on' => now(),
        ]);
    }
}
