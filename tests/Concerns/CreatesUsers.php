<?php

namespace Tests\Concerns;

use App\Auth\Role;
use App\Models\User;

trait CreatesUsers
{
    /**
     * A login with the given roles (every role by default), as a synced Bitbucket member would have.
     *
     * @param string[] $roles
     */
    protected function user(array $roles = Role::ALL, string $email = 'jane@example.com', string $name = 'Jane'): User
    {
        $user = new User(['name' => $name, 'email' => $email]);
        $user->uuid = $email === 'jane@example.com' ? '0b2f1c7e-1111-4222-8333-444455556666' : fake()->uuid();
        $user->password = 'secret-password';
        $user->save();
        $user->syncRoles($roles);

        return $user;
    }
}
