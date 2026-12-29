<?php

namespace Tests\Feature;

use App\Auth\Role;
use App\Models\AgentFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesUsers;
use Tests\TestCase;

/**
 * Every page and action needs its permission (App\Auth\Permission), held through roles (config/permissions.php).
 * A forbidden action answers 403; an allowed one anything else (the review pages redirect to add a Bitbucket token).
 */
class WebPermissionsTest extends TestCase
{
    use CreatesUsers, RefreshDatabase;

    public static function actions(): array
    {
        $review = 'pull-requests/acme/api/7';

        return [
            'notifications page' => ['get', 'notifications', [Role::CONFIGURATION_MANAGER]],
            'send emails' => ['post', 'notifications/emails', [Role::CONFIGURATION_MANAGER]],
            'save settings' => ['put', 'configuration', [Role::CONFIGURATION_MANAGER]],
            'save logins and roles' => ['put', 'configuration/users', [Role::CONFIGURATION_MANAGER]],
            'develop page' => ['get', 'develop', [Role::DEVELOPER]],
            'files page' => ['get', 'files', [Role::REVIEWER, Role::CODE_RULES_MANAGER, Role::REVIEW_RULES_MANAGER]],
            'create mcp token' => ['post', 'configuration/mcp-token', [Role::DEVELOPER, Role::REVIEWER, Role::CODE_RULES_MANAGER, Role::REVIEW_RULES_MANAGER]],
            'remove mcp token' => ['delete', 'configuration/mcp-token', [Role::DEVELOPER, Role::REVIEWER, Role::CODE_RULES_MANAGER, Role::REVIEW_RULES_MANAGER]],
            // Developers read pull requests (their agents read the diffs), so they may open the review page too.
            'save bitbucket token' => ['post', 'configuration/bitbucket-token', [Role::DEVELOPER, Role::REVIEWER]],
            'remove bitbucket token' => ['delete', 'configuration/bitbucket-token', [Role::DEVELOPER, Role::REVIEWER]],
            'review page' => ['get', $review, [Role::DEVELOPER, Role::REVIEWER]],
            'file content' => ['get', "$review/file", [Role::DEVELOPER, Role::REVIEWER]],
            'mark viewed' => ['put', "$review/viewed", [Role::DEVELOPER, Role::REVIEWER]],
            'add draft' => ['post', "$review/drafts", [Role::REVIEWER]],
            'edit draft' => ['put', "$review/drafts/1", [Role::REVIEWER]],
            'delete draft' => ['delete', "$review/drafts/1", [Role::REVIEWER]],
            'publish drafts' => ['post', "$review/drafts/publish", [Role::REVIEWER]],
            'approve' => ['put', "$review/review-state", [Role::REVIEWER]],
            'edit comment' => ['put', "$review/comments/1", [Role::REVIEWER]],
            'delete comment' => ['delete', "$review/comments/1", [Role::REVIEWER]],
            'resolve comment' => ['put', "$review/comments/1/resolution", [Role::REVIEWER]],
        ];
    }

    #[DataProvider('actions')]
    public function test_only_the_roles_with_the_permission_may_use_an_action(string $method, string $url, array $allowedRoles): void
    {
        foreach (Role::ALL as $role) {
            $response = $this->actingAs($this->withAccess($this->user([$role], "$role@example.com", $role), ['acme']))->$method($url);
            if (in_array($role, $allowedRoles, true)) {
                $this->assertNotSame(403, $response->status(), "$role should be allowed: $method $url");
            } else {
                $response->assertForbidden();
            }
        }
    }

    public function test_the_team_pages_open_for_their_roles(): void
    {
        $this->actingAs($this->user([Role::CONFIGURATION_MANAGER]))->get('notifications')->assertOk();
        $this->actingAs($this->user([Role::REVIEW_RULES_MANAGER], 'rules@example.com'))->get('files')->assertOk()->assertSee('Add a file');
        $this->actingAs($this->user([Role::REVIEWER], 'reader@example.com'))->get('files')->assertOk()->assertDontSee('Add a file')
            ->assertSee('Changing them takes the code rules manager or review rules manager role');
        $this->actingAs($this->withAccess($this->user([Role::REVIEWER], 'rev@example.com'), ['acme']))->get('pull-requests/acme/api/7')->assertRedirect(url('configuration') . '#bitbucket');
    }

    public function test_everyone_may_open_their_account_page_and_change_their_password(): void
    {
        foreach (Role::ALL as $role) {
            $user = $this->user([$role], "$role@example.com", $role);
            $this->actingAs($user)->get('configuration')->assertOk()->assertSee('Your password');
            $this->actingAs($user)->put('configuration/password', [
                'current_password' => 'secret-password', 'password' => 'new-password-1', 'password_confirmation' => 'new-password-1',
            ])->assertRedirect();
        }
    }

    public function test_the_list_is_for_reviewers_and_sends_others_to_their_first_page(): void
    {
        $this->actingAs($this->user([Role::REVIEWER]))->get('/')->assertOk();
        $this->actingAs($this->user([Role::DEVELOPER], 'dev@example.com'))->get('/')->assertRedirect(url('develop'));
        $this->actingAs($this->user([Role::CODE_RULES_MANAGER], 'rules@example.com'))->get('/')->assertRedirect(url('files'));
        $this->actingAs($this->user([Role::CONFIGURATION_MANAGER], 'admin@example.com'))->get('/')->assertRedirect(url('notifications'));
    }

    public function test_logging_in_lands_on_the_first_allowed_page(): void
    {
        $this->user([Role::DEVELOPER]);

        $this->post('login', ['email' => 'jane@example.com', 'password' => 'secret-password'])->assertRedirect(url('develop'));
    }

    public function test_the_navigation_and_account_page_show_only_what_the_roles_allow(): void
    {
        $developer = $this->actingAs($this->user([Role::DEVELOPER]))->get('configuration');
        $developer->assertSee('MCP for agents')->assertSee('Your Bitbucket API token')->assertSee('>Account<', false)->assertSee('>Develop<', false)
            ->assertDontSee('Assignee source')->assertDontSee('Logins and roles')
            ->assertDontSee('>Reviews<', false)->assertDontSee('>Files<', false)->assertDontSee('Send Emails');

        $reviewer = $this->actingAs($this->user([Role::REVIEWER], 'rev@example.com'))->get('configuration');
        $reviewer->assertSee('Your Bitbucket API token')->assertSee('MCP for agents')->assertSee('>Reviews<', false)->assertSee('>Files<', false)
            ->assertDontSee('Assignee source')->assertDontSee('>Develop<', false);

        $manager = $this->actingAs($this->user([Role::CONFIGURATION_MANAGER], 'admin@example.com'))->get('configuration');
        $manager->assertSee('Assignee source')->assertSee('Logins and roles')->assertSee('Send Emails')->assertSee('>Configuration<', false)
            ->assertDontSee('MCP for agents')->assertDontSee('Your Bitbucket API token');
    }

    public function test_a_file_is_added_changed_and_deleted_only_with_the_permission_of_its_kind(): void
    {
        $codeManager = $this->user([Role::CODE_RULES_MANAGER]);
        $reviewManager = $this->user([Role::REVIEW_RULES_MANAGER], 'rev@example.com');
        $code = AgentFile::create(['name' => 'code.md', 'kind' => 'code', 'content' => 'CODE']);
        $review = AgentFile::create(['name' => 'review.md', 'kind' => 'review', 'content' => 'REVIEW']);

        $this->actingAs($codeManager)->post('files', ['name' => 'new-code.md', 'kind' => 'code', 'content' => 'X'])->assertRedirect();
        $this->actingAs($codeManager)->post('files', ['name' => 'new-review.md', 'kind' => 'review', 'content' => 'X'])->assertForbidden();
        $this->actingAs($reviewManager)->post('files', ['name' => 'new-review.md', 'kind' => 'review', 'content' => 'X'])->assertRedirect();

        $this->actingAs($codeManager)->put("files/{$code->id}", ['name' => 'code.md', 'kind' => 'code', 'content' => 'CHANGED'])->assertRedirect();
        $this->actingAs($codeManager)->put("files/{$review->id}", ['name' => 'review.md', 'kind' => 'review', 'content' => 'CHANGED'])->assertForbidden();
        $this->actingAs($codeManager)->put("files/{$code->id}", ['name' => 'code.md', 'kind' => 'review', 'content' => 'CHANGED'])->assertForbidden();
        $this->actingAs($reviewManager)->put("files/{$code->id}", ['name' => 'code.md', 'kind' => 'review', 'content' => 'CHANGED'])->assertForbidden();
        $this->assertSame('code', $code->fresh()->kind);
        $this->actingAs($this->user([Role::CODE_RULES_MANAGER, Role::REVIEW_RULES_MANAGER], 'both@example.com'))
            ->put("files/{$code->id}", ['name' => 'code.md', 'kind' => 'review', 'content' => 'CHANGED'])->assertRedirect();
        $this->assertSame('review', $code->fresh()->kind);

        $this->actingAs($codeManager)->delete("files/{$review->id}")->assertForbidden();
        $this->actingAs($reviewManager)->delete("files/{$review->id}")->assertRedirect();
        $this->assertNull($review->fresh());
    }

    public function test_the_files_page_shows_files_of_other_kinds_read_only(): void
    {
        AgentFile::create(['name' => 'code.md', 'kind' => 'code', 'content' => 'CODE CONTENT']);
        AgentFile::create(['name' => 'review.md', 'kind' => 'review', 'content' => 'REVIEW CONTENT']);

        $page = $this->actingAs($this->user([Role::CODE_RULES_MANAGER]))->get('files')->assertOk();
        $page->assertSee('CODE CONTENT')->assertSee('REVIEW CONTENT')->assertSee('Add a file');
        $this->assertSame(1, substr_count($page->getContent(), 'class="agent-file-edit"'), 'only the code file has an edit form');
        $this->assertStringNotContainsString('Review: reviewers only</option>', $page->getContent(), 'the review kind is not offered');
    }
}
