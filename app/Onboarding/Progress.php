<?php

namespace App\Onboarding;

use App\Enums\TaskStatus;
use App\Models\PlanTask;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Progress of a plan or a stage. A task counts as finished when it is done and, if it asks for one, the employee has
 * confirmed it. A plan is complete when every task is finished.
 */
final readonly class Progress
{
    public function __construct(
        public int $total,
        public int $finished,
        public int $awaitingConfirmation,
        public int $overdue,
    ) {}

    /** @param  iterable<PlanTask>  $tasks */
    public static function of(iterable $tasks, ?CarbonImmutable $today = null): self
    {
        $tasks = Collection::make($tasks);
        $today ??= CarbonImmutable::today();

        return new self(
            total: $tasks->count(),
            finished: $tasks->filter(fn (PlanTask $t) => $t->isFinished())->count(),
            awaitingConfirmation: $tasks->filter(fn (PlanTask $t) => $t->needsConfirmation())->count(),
            overdue: $tasks->filter(fn (PlanTask $t) => $t->status($today, 0) === TaskStatus::Overdue)->count(),
        );
    }

    /** Whole percent, rounded down so that 100 % always means everything is finished. */
    public function percent(): int
    {
        return $this->total === 0 ? 0 : intdiv($this->finished * 100, $this->total);
    }

    public function isComplete(): bool
    {
        return $this->total > 0 && $this->finished === $this->total;
    }

    public function remaining(): int
    {
        return $this->total - $this->finished;
    }
}
