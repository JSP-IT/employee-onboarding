<?php

namespace Tests\Unit;

use App\Enums\TaskStatus;
use App\Models\PlanTask;
use App\Onboarding\Progress;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class ProgressTest extends TestCase
{
    private CarbonImmutable $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->today = CarbonImmutable::parse('2026-12-10');
    }

    public function test_task_status_follows_the_deadline_and_the_confirmation(): void
    {
        $this->assertSame(TaskStatus::Overdue, $this->task('2026-12-09')->status($this->today, 3));
        $this->assertSame(TaskStatus::DueSoon, $this->task('2026-12-10')->status($this->today, 3));
        $this->assertSame(TaskStatus::DueSoon, $this->task('2026-12-13')->status($this->today, 3));
        $this->assertSame(TaskStatus::Open, $this->task('2026-12-14')->status($this->today, 3));
        $this->assertSame(TaskStatus::Open, $this->task('2026-12-11')->status($this->today, 0));
        $this->assertSame(TaskStatus::Done, $this->task('2026-12-01', done: true)->status($this->today, 3));
        $this->assertSame(TaskStatus::AwaitingConfirmation, $this->task('2026-12-01', done: true, confirm: true)->status($this->today, 3));
        $this->assertSame(TaskStatus::Done, $this->task('2026-12-01', done: true, confirm: true, confirmed: true)->status($this->today, 3));
    }

    public function test_progress_counts_finished_tasks_and_rounds_down(): void
    {
        $progress = Progress::of([
            $this->task('2026-12-01', done: true),
            $this->task('2026-12-02', done: true, confirm: true),
            $this->task('2026-12-03'),
        ], $this->today);

        $this->assertSame(3, $progress->total);
        $this->assertSame(1, $progress->finished);
        $this->assertSame(1, $progress->awaitingConfirmation);
        $this->assertSame(1, $progress->overdue);
        $this->assertSame(33, $progress->percent());
        $this->assertSame(2, $progress->remaining());
        $this->assertFalse($progress->isComplete());
    }

    public function test_a_plan_is_complete_only_when_every_task_is_finished(): void
    {
        $this->assertFalse(Progress::of([], $this->today)->isComplete());
        $this->assertSame(0, Progress::of([], $this->today)->percent());

        $tasks = array_fill(0, 199, $this->task('2026-12-01', done: true));
        $tasks[] = $this->task('2026-12-20');
        $almost = Progress::of($tasks, $this->today);
        $this->assertSame(99, $almost->percent(), '199 of 200 is not shown as 100 %');

        $done = Progress::of([$this->task('2026-12-01', done: true), $this->task('2026-12-01', done: true, confirm: true, confirmed: true)], $this->today);
        $this->assertTrue($done->isComplete());
        $this->assertSame(100, $done->percent());
    }

    private function task(string $due, bool $done = false, bool $confirm = false, bool $confirmed = false): PlanTask
    {
        $task = new PlanTask(['due_date' => $due, 'requires_confirmation' => $confirm, 'title' => 'Task']);
        $task->forceFill([
            'completed_at' => $done ? $this->today->subDay() : null,
            'confirmed_at' => $confirmed ? $this->today : null,
        ]);

        return $task;
    }
}
