<?php

namespace App\Enums;

enum UserRole: string
{
    /** Sees and completes their own onboarding plan and the tasks assigned to them. */
    case Employee = 'employee';

    /** Also manages templates and creates and follows the plans they supervise. */
    case Supervisor = 'supervisor';

    /** Also sees every plan, manages users and settings, and exports and deletes personal data. */
    case Admin = 'admin';

    public function label(): string
    {
        return __('enums.role.'.$this->value);
    }

    public function description(): string
    {
        return __('enums.role_description.'.$this->value);
    }

    public function canSupervise(): bool
    {
        return $this !== self::Employee;
    }

    /**
     * The role that single sign-on gives: the most privileged of the provider's roles, compared case-insensitively.
     * Unknown roles are ignored; null means no role in this application. The cases are declared from the least to
     * the most privileged.
     *
     * @param  list<string>  $roles
     */
    public static function fromProviderRoles(array $roles): ?self
    {
        $rank = array_flip(array_map(fn (self $role) => $role->value, self::cases()));
        $best = null;
        foreach ($roles as $name) {
            $role = self::tryFrom(mb_strtolower(trim($name)));
            if ($role !== null && ($best === null || $rank[$role->value] > $rank[$best->value])) {
                $best = $role;
            }
        }

        return $best;
    }
}
