<?php

namespace App\Enums;

/** Who is responsible for a task. Employee and supervisor follow the plan, so a new supervisor takes over their tasks. */
enum Responsible: string
{
    case Employee = 'employee';
    case Supervisor = 'supervisor';
    case User = 'user';

    public function label(): string
    {
        return __('enums.responsible.'.$this->value);
    }
}
