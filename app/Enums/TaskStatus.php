<?php

namespace App\Enums;

/** The state of a task on a given day. Colour, icon and text are always shown together. */
enum TaskStatus: string
{
    case Overdue = 'overdue';
    case DueSoon = 'due_soon';
    case Open = 'open';
    case AwaitingConfirmation = 'awaiting_confirmation';
    case Done = 'done';

    public function label(): string
    {
        return __('enums.task_status.'.$this->value);
    }

    public function badgeClass(): string
    {
        return 'task-'.str_replace('_', '-', $this->value);
    }

    public function icon(): string
    {
        return match ($this) {
            self::Overdue => '!',
            self::DueSoon => '◷',
            self::Open => '○',
            self::AwaitingConfirmation => '◐',
            self::Done => '✓',
        };
    }

    public function isFinished(): bool
    {
        return $this === self::Done;
    }
}
