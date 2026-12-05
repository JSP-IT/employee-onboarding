<?php

namespace App\Enums;

enum PlanStatus: string
{
    case Active = 'active';
    case Completed = 'completed';
    case Archived = 'archived';

    public function label(): string
    {
        return __('enums.plan_status.'.$this->value);
    }

    public function badgeClass(): string
    {
        return match ($this) {
            self::Active => 'status-active',
            self::Completed => 'status-done',
            self::Archived => 'status-archived',
        };
    }
}
