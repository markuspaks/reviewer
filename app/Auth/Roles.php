<?php

namespace App\Auth;

use App\Models\User;
use App\Models\UserRole;
use InvalidArgumentException;

/**
 * Assigns roles, keeping at least one configuration manager, since only they can assign roles.
 */
class Roles
{
    public const NO_MANAGER_LEFT = 'There would be no configuration manager left. Give the role to someone else first.';

    /**
     * @param string[] $roles Role constants; anything else is refused
     *
     * @throws InvalidArgumentException when a role is unknown or no configuration manager would be left
     */
    public static function assign(User $user, array $roles): void
    {
        foreach ($roles as $role) {
            if (!is_string($role) || !Role::isValid($role)) {
                throw new InvalidArgumentException('Unknown role "' . (is_scalar($role) ? $role : gettype($role)) . '". Roles: ' . implode(', ', Role::ALL) . '.');
            }
        }

        if (!in_array(Role::CONFIGURATION_MANAGER, $roles, true)
            && $user->hasRole(Role::CONFIGURATION_MANAGER)
            && !self::hasOtherConfigurationManager($user)) {
            throw new InvalidArgumentException(self::NO_MANAGER_LEFT);
        }

        $user->syncRoles($roles);
    }

    public static function hasOtherConfigurationManager(User $user): bool
    {
        return UserRole::where('role', Role::CONFIGURATION_MANAGER)->where('user_uuid', '!=', $user->uuid)->exists();
    }

    /**
     * The roles a new login gets when none are chosen: the first login of an installation gets every role (someone has
     * to be able to assign them), later ones are reviewers.
     *
     * @return string[]
     */
    public static function defaultForNewUser(): array
    {
        return UserRole::exists() ? [Role::REVIEWER] : Role::ALL;
    }
}
