<?php

namespace App\Enums;

enum TaskKind: string
{
    case Task = 'task';
    case Training = 'training';
    case Session = 'session';

    public function label(): string
    {
        return __('enums.kind.'.$this->value);
    }

    /** Training and orientation sessions can have a time, a place and a duration. */
    public function isScheduled(): bool
    {
        return $this !== self::Task;
    }
}
