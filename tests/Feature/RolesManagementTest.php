<?php

namespace Tests\Feature;

use App\Auth\Permission;
use App\Auth\Role;
use App\Auth\Roles;
use App\Models\BitbucketUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesUsers;
use Tests\TestCase;

/**
 * Roles are assigned on the Configuration page and with reviewer:user, and a configuration manager always remains.
 */
class RolesManagementTest extends TestCase
{
    use CreatesUsers, RefreshDatabase;

    public function test_a_configuration_manager_sets_logins_and_roles(): void
    {
        $manager = $this->user([Role::CONFIGURATION_MANAGER]);
        $this->member('{aaaaaaaa-0000-4000-8000-000000000001}', 'ann');

        $this->actingAs($manager)->put('configuration/users', ['users' => [
            $manager->uuid => ['uuid' => $manager->uuid, 'name' => 'Jane', 'email' => 'jane@example.com', 'roles' => [Role::CONFIGURATION_MANAGER, Role::REVIEWER]],
            'aaaaaaaa-0000-4000-8000-000000000001' => ['uuid' => 'aaaaaaaa-0000-4000-8000-000000000001', 'name' => 'ann', 'email' => 'ann@example.com', 'roles' => [Role::DEVELOPER]],
        ]])->assertRedirect(url('configuration') . '#users')->assertSessionHas('status', 'Logins and roles saved.');

        $this->assertSame([Role::REVIEWER, Role::CONFIGURATION_MANAGER], $manager->fresh()->roleNames());
        $ann = User::find('aaaaaaaa-0000-4000-8000-000000000001');
        $this->assertSame('ann@example.com', $ann->email);
        $this->assertSame([Role::DEVELOPER], $ann->roleNames());
    }

    public function test_the_last_configuration_manager_cannot_drop_the_role_but_can_pass_it_on_in_one_save(): void
    {
        $manager = $this->user([Role::CONFIGURATION_MANAGER]);
        $other = $this->user([Role::REVIEWER], 'ann@example.com', 'Ann');
        $rows = fn(array $managerRoles, array $otherRoles) => ['users' => [
            $manager->uuid => ['uuid' => $manager->uuid, 'name' => 'Jane', 'email' => 'jane@example.com', 'roles' => $managerRoles],
            $other->uuid => ['uuid' => $other->uuid, 'name' => 'Ann', 'email' => 'ann@example.com', 'roles' => $otherRoles],
        ]];

        $this->actingAs($manager)->put('configuration/users', $rows([Role::REVIEWER], [Role::REVIEWER]))
            ->assertSessionHasErrors(['users' => Roles::NO_MANAGER_LEFT]);
        $this->assertTrue($manager->fresh()->hasRole(Role::CONFIGURATION_MANAGER));

        $this->actingAs($manager)->put('configuration/users', $rows([Role::REVIEWER], [Role::REVIEWER, Role::CONFIGURATION_MANAGER]))
            ->assertSessionHasNoErrors();
        $this->assertFalse($manager->fresh()->hasRole(Role::CONFIGURATION_MANAGER));
        $this->assertTrue($other->fresh()->hasRole(Role::CONFIGURATION_MANAGER));
    }

    public function test_without_the_roles_permission_only_the_logins_are_saved(): void
    {
        $manager = $this->user([Role::CONFIGURATION_MANAGER]);
        $other = $this->user([Role::REVIEWER], 'ann@example.com', 'Ann');
        config(['permissions.roles.' . Role::CONFIGURATION_MANAGER => array_diff(Role::permissions(Role::CONFIGURATION_MANAGER), [Permission::ROLES_ASSIGN])]);

        $this->actingAs($manager)->put('configuration/users', ['users' => [
            $other->uuid => ['uuid' => $other->uuid, 'name' => 'Ann', 'email' => 'ann.new@example.com', 'roles' => [Role::DEVELOPER]],
        ]])->assertSessionHasNoErrors()->assertSessionHas('status', 'Logins saved.');

        $this->assertSame('ann.new@example.com', $other->fresh()->email);
        $this->assertSame([Role::REVIEWER], $other->fresh()->roleNames());
    }

    public function test_unknown_roles_are_refused(): void
    {
        $manager = $this->user([Role::CONFIGURATION_MANAGER]);

        $this->actingAs($manager)->put('configuration/users', ['users' => [
            $manager->uuid => ['uuid' => $manager->uuid, 'name' => 'Jane', 'email' => 'jane@example.com', 'roles' => ['superuser']],
        ]])->assertSessionHasErrors(["users.{$manager->uuid}.roles.0" => 'Choose roles from the list.']);
        $this->assertSame([Role::CONFIGURATION_MANAGER], $manager->fresh()->roleNames());
    }

    public function test_the_first_login_gets_every_role_and_later_ones_are_reviewers_unless_roles_are_passed(): void
    {
        $this->member('{aaaaaaaa-0000-4000-8000-000000000001}', 'ann');
        $this->member('{aaaaaaaa-0000-4000-8000-000000000002}', 'bob');
        $this->member('{aaaaaaaa-0000-4000-8000-000000000003}', 'cid');

        $this->artisan('reviewer:user', ['email' => 'ann@example.com', '--member' => 'ann', '--generate' => true])
            ->expectsOutputToContain('Roles: Developer, Reviewer, Code rules manager, Review rules manager, Configuration manager')
            ->assertSuccessful();
        $this->artisan('reviewer:user', ['email' => 'bob@example.com', '--member' => 'bob', '--generate' => true])
            ->expectsOutputToContain('Roles: Reviewer')
            ->assertSuccessful();
        $this->artisan('reviewer:user', ['email' => 'cid@example.com', '--member' => 'cid', '--generate' => true, '--role' => [Role::DEVELOPER, Role::CODE_RULES_MANAGER]])
            ->expectsOutputToContain('Roles: Developer, Code rules manager')
            ->assertSuccessful();

        $this->assertSame(Role::ALL, User::where('email', 'ann@example.com')->first()->roleNames());
        $this->assertSame([Role::REVIEWER], User::where('email', 'bob@example.com')->first()->roleNames());
        $this->assertSame([Role::DEVELOPER, Role::CODE_RULES_MANAGER], User::where('email', 'cid@example.com')->first()->roleNames());
    }

    public function test_the_command_changes_roles_without_the_password_and_keeps_a_configuration_manager(): void
    {
        $manager = $this->user([Role::CONFIGURATION_MANAGER]);
        $password = $manager->password;

        $this->artisan('reviewer:user', ['email' => 'jane@example.com', '--keep-password' => true, '--role' => [Role::REVIEWER]])
            ->expectsOutputToContain(Roles::NO_MANAGER_LEFT)
            ->assertFailed();
        $this->artisan('reviewer:user', ['email' => 'jane@example.com', '--keep-password' => true, '--role' => [Role::REVIEWER, Role::CONFIGURATION_MANAGER]])
            ->expectsOutputToContain('Roles: Reviewer, Configuration manager')
            ->assertSuccessful();
        $this->artisan('reviewer:user', ['email' => 'jane@example.com', '--keep-password' => true, '--role' => ['superuser']])
            ->expectsOutputToContain('Unknown role "superuser"')
            ->assertFailed();
        $this->artisan('reviewer:user', ['email' => 'jane@example.com', '--keep-password' => true])
            ->expectsOutputToContain('Pass the roles to set with --role.')
            ->assertFailed();

        $this->assertSame($password, $manager->fresh()->password);
        $this->assertSame([Role::REVIEWER, Role::CONFIGURATION_MANAGER], $manager->fresh()->roleNames());
    }

    protected function member(string $uuid, string $nickname): BitbucketUser
    {
        return BitbucketUser::create(['uuid' => $uuid, 'nickname' => $nickname, 'data' => ['display_name' => ucfirst($nickname), 'nickname' => $nickname]]);
    }
}
