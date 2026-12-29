<?php

namespace Tests\Feature;

use App\Models\BitbucketUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * reviewer:user finds the Bitbucket member of a new login by its email in Jira, and needs --member when it can't.
 */
class ManageUserTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_new_login_is_linked_to_the_member_jira_finds_by_the_email(): void
    {
        config(['services.jira' => ['url' => 'https://acme.atlassian.net', 'email' => 'bot@example.com', 'api_token' => 'test']]);
        BitbucketUser::create(['uuid' => '{aaaaaaaa-0000-4000-8000-000000000001}', 'account_id' => 'acc-ann', 'nickname' => 'ann', 'data' => ['display_name' => 'Ann', 'nickname' => 'ann']]);
        BitbucketUser::create(['uuid' => '{aaaaaaaa-0000-4000-8000-000000000002}', 'account_id' => 'acc-bob', 'nickname' => 'bob', 'data' => ['display_name' => 'Bob', 'nickname' => 'bob']]);
        Http::fake(['acme.atlassian.net/rest/api/3/user/search*' => Http::response([
            ['accountId' => 'acc-other', 'accountType' => 'atlassian', 'emailAddress' => 'bob@example.com.au', 'displayName' => 'Other Bob'],
            ['accountId' => 'acc-bob', 'accountType' => 'atlassian', 'emailAddress' => 'Bob@example.com', 'displayName' => 'Bob'],
        ])]);

        $this->artisan('reviewer:user', ['email' => 'bob@example.com', '--generate' => true])
            ->expectsOutputToContain('Found Bob (bob) by the email in Jira.')
            ->assertSuccessful();

        $this->assertSame('bob@example.com', User::find('aaaaaaaa-0000-4000-8000-000000000002')->email);
        Http::assertSent(fn(Request $request) => $request['query'] === 'bob@example.com');
    }

    public function test_a_single_person_found_with_a_hidden_email_is_linked(): void
    {
        config(['services.jira' => ['url' => 'https://acme.atlassian.net', 'email' => 'bot@example.com', 'api_token' => 'test']]);
        BitbucketUser::create(['uuid' => '{aaaaaaaa-0000-4000-8000-000000000001}', 'account_id' => 'acc-ann', 'nickname' => 'ann', 'data' => ['display_name' => 'Ann', 'nickname' => 'ann']]);
        Http::fake(['acme.atlassian.net/rest/api/3/user/search*' => Http::response([
            ['accountId' => 'acc-app', 'accountType' => 'app', 'displayName' => 'Some app'],
            ['accountId' => 'acc-ann', 'accountType' => 'atlassian', 'displayName' => 'Ann'],
        ])]);

        $this->artisan('reviewer:user', ['email' => 'ann@example.com', '--generate' => true])
            ->expectsOutputToContain('Found Ann (ann) by the email in Jira.')
            ->assertSuccessful();

        $this->assertSame('ann@example.com', User::find('aaaaaaaa-0000-4000-8000-000000000001')->email);
    }

    public function test_member_is_needed_when_jira_does_not_find_one_member(): void
    {
        config(['services.jira' => ['url' => 'https://acme.atlassian.net', 'email' => 'bot@example.com', 'api_token' => 'test']]);
        BitbucketUser::create(['uuid' => '{aaaaaaaa-0000-4000-8000-000000000001}', 'account_id' => 'acc-ann', 'nickname' => 'ann', 'data' => ['display_name' => 'Ann', 'nickname' => 'ann']]);
        BitbucketUser::create(['uuid' => '{aaaaaaaa-0000-4000-8000-000000000002}', 'account_id' => 'acc-bob', 'nickname' => 'bob', 'data' => ['display_name' => 'Bob', 'nickname' => 'bob']]);
        Http::fakeSequence('acme.atlassian.net/rest/api/3/user/search*')
            ->push([])
            ->push([
                ['accountId' => 'acc-ann', 'accountType' => 'atlassian', 'displayName' => 'Ann'],
                ['accountId' => 'acc-bob', 'accountType' => 'atlassian', 'displayName' => 'Bob'],
            ])
            ->push([['accountId' => 'acc-stranger', 'accountType' => 'atlassian', 'emailAddress' => 'ann@example.com']])
            ->push('Forbidden', 403);

        // Nobody found, two people with hidden emails, someone who isn't a member, and a login that may not search.
        for ($i = 0; $i < 4; $i++) {
            $this->artisan('reviewer:user', ['email' => 'ann@example.com', '--generate' => true, '--no-interaction' => true])
                ->expectsOutputToContain('ann@example.com is new: pass --member=<Bitbucket nickname>.')
                ->assertFailed();
        }

        $this->assertSame(0, User::count());
    }

    public function test_member_wins_over_the_lookup_and_jira_is_not_asked(): void
    {
        config(['services.jira' => ['url' => 'https://acme.atlassian.net', 'email' => 'bot@example.com', 'api_token' => 'test']]);
        BitbucketUser::create(['uuid' => '{aaaaaaaa-0000-4000-8000-000000000001}', 'account_id' => 'acc-ann', 'nickname' => 'ann', 'data' => ['display_name' => 'Ann', 'nickname' => 'ann']]);
        Http::fake();

        $this->artisan('reviewer:user', ['email' => 'ann@example.com', '--member' => 'ann', '--generate' => true])->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame('ann@example.com', User::find('aaaaaaaa-0000-4000-8000-000000000001')->email);
    }
}
