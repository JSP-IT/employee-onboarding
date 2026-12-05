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
}
