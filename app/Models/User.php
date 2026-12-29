<?php

namespace App\Models;

use App\Auth\Access;
use App\Auth\Permission;
use App\Auth\Role;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * A Reviewer user. uuid is their Bitbucket account uuid (without braces): their unsent comments, viewed files and
 * Bitbucket participation are keyed by it. Created with `php artisan reviewer:user`. What they may do comes from
 * their roles (App\Auth\Role): the union of the roles' permissions (App\Auth\Permission), each a gate.
 *
 * @property string $uuid
 * @property string $name
 * @property string|null $email login email, also where notification emails go
 * @property string|null $bitbucket_email Atlassian account email for the API token, when it differs from email
 * @property string|null $bitbucket_api_token personal Atlassian API token, encrypted
 * @property string|null $mcp_token sha256 of the MCP token
 */
class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasUuids, HasFactory, Notifiable;

    public $primaryKey = 'uuid';

    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'bitbucket_api_token',
        'mcp_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'bitbucket_api_token' => 'encrypted',
        ];
    }

    protected ?Access $access = null;

    /**
     * Which Bitbucket workspaces and Jira projects the user sees here.
     */
    public function access(): Access
    {
        return $this->access ??= new Access($this);
    }

    public function hasBitbucketToken(): bool
    {
        return $this->bitbucket_api_token !== null && $this->bitbucket_api_token !== '';
    }

    public function bitbucketEmail(): ?string
    {
        return $this->bitbucket_email ?: $this->email;
    }

    public function roles(): HasMany
    {
        return $this->hasMany(UserRole::class, 'user_uuid', 'uuid');
    }

    /**
     * @return string[] the user's roles (Role constants), sorted as Role::ALL
     */
    public function roleNames(): array
    {
        $roles = $this->roles->pluck('role')->all();

        return array_values(array_filter(Role::ALL, fn(string $role) => in_array($role, $roles, true)));
    }

    public function hasRole(string $role): bool
    {
        return in_array($role, $this->roleNames(), true);
    }

    /**
     * @return string[] every permission of the user's roles
     */
    public function permissions(): array
    {
        $permissions = [];
        foreach ($this->roleNames() as $role) {
            $permissions = [...$permissions, ...Role::permissions($role)];
        }

        return array_values(array_unique($permissions));
    }

    public function hasPermission(string $permission): bool
    {
        return in_array($permission, $this->permissions(), true);
    }

    public function hasMcpPermission(): bool
    {
        return array_any($this->permissions(), fn(string $permission) => in_array($permission, Permission::MCP_TOOLS, true));
    }

    /**
     * Replace the user's roles. Use Roles::assign() to keep a configuration manager around.
     *
     * @param string[] $roles
     */
    public function syncRoles(array $roles): void
    {
        $roles = array_values(array_filter(Role::ALL, fn(string $role) => in_array($role, $roles, true)));
        $this->roles()->whereNotIn('role', $roles)->delete();
        foreach (array_diff($roles, $this->roles()->pluck('role')->all()) as $role) {
            $this->roles()->create(['role' => $role]);
        }
        $this->unsetRelation('roles');
    }
}
