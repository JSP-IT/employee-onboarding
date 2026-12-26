<?php

namespace App\Reports;

use App\Enums\TaskStatus;
use App\Models\Plan;
use App\Models\PlanTask;
use App\Models\Setting;
use App\Models\User;
use App\Support\Format;
use Carbon\CarbonImmutable;

/** The onboarding completion report of a plan as an A4 PDF, in the current language. */
final class CompletionReport
{
    private const LEFT = 50;

    private const RIGHT = PdfDocument::WIDTH - 50;

    private const BOTTOM = PdfDocument::HEIGHT - 60;

    /** Table columns: key and width in points (together the width of the page between the margins). */
    private const COLUMNS = ['task' => 170, 'responsible' => 95, 'due' => 58, 'completed' => 102, 'confirmation' => 70.28];

    private PdfDocument $pdf;

    private float $y = 0;

    public function render(Plan $plan, User $generatedBy, ?CarbonImmutable $today = null): string
    {
        $today ??= CarbonImmutable::today();
        $plan->loadMissing(['stages.tasks.completedBy', 'stages.tasks.confirmedBy', 'stages.tasks.responsibleUser', 'supervisor', 'tasks']);
        foreach ($plan->stages as $stage) {
            foreach ($stage->tasks as $task) {
                $task->setRelation('plan', $plan);
            }
        }
        $settings = Setting::current();
        $progress = $plan->progress();

        $this->pdf = new PdfDocument(__('report.title').' – '.$plan->employee_name, __('app.name'));
        $this->pdf->footer(
            __('report.generated', ['time' => Format::dateTime(now()), 'name' => $generatedBy->name]),
            __('report.page', ['page' => '{page}', 'pages' => '{pages}']),
        );
        $this->y = 56;

        if ($settings->organization_name) {
            $this->pdf->text(self::LEFT, $this->y, $settings->organization_name, 10, false, '#475569');
            $this->y += 22;
        }
        $this->pdf->text(self::LEFT, $this->y, __('report.title'), 20, true, '#115e59');
        $this->y += 24;
        $this->pdf->text(self::LEFT, $this->y, $plan->employee_name, 14, true);
        $this->y += 22;

        $details = [
            [__('plans.fields.job_title'), $plan->job_title ?: '–'],
            [__('plans.fields.team'), $plan->team ?: '–'],
            [__('plans.fields.supervisor'), $plan->supervisor->name ?? __('plans.no_supervisor')],
            [__('plans.fields.start_date'), Format::date($plan->start_date)],
            [__('plans.fields.status'), $plan->status->label().($plan->completed_at ? ' ('.Format::date($plan->completed_at).')' : '')],
            [__('report.progress'), __('report.progress_value', ['finished' => $progress->finished, 'total' => $progress->total, 'percent' => $progress->percent()])],
        ];
        foreach (array_chunk($details, 2) as $pair) {
            foreach ($pair as $column => [$label, $value]) {
                $x = self::LEFT + $column * 250;
                $this->pdf->text($x, $this->y, $label, 8, true, '#64748b');
                $this->pdf->text($x, $this->y + 12, $value, 10);
            }
            $this->y += 30;
        }

        // Progress bar.
        $barWidth = self::RIGHT - self::LEFT;
        $this->pdf->rect(self::LEFT, $this->y, $barWidth, 8, '#e2e8f0');
        if ($progress->percent() > 0) {
            $this->pdf->rect(self::LEFT, $this->y, $barWidth * $progress->percent() / 100, 8, $progress->isComplete() ? '#047857' : '#0f766e');
        }
        $this->y += 20;
        if ($progress->awaitingConfirmation > 0 || $progress->overdue > 0) {
            $notes = array_filter([
                $progress->overdue > 0 ? trans_choice('report.overdue_count', $progress->overdue, ['count' => $progress->overdue]) : null,
                $progress->awaitingConfirmation > 0 ? trans_choice('report.awaiting_count', $progress->awaitingConfirmation, ['count' => $progress->awaitingConfirmation]) : null,
            ]);
            $this->pdf->text(self::LEFT, $this->y, implode(' · ', $notes), 9, true, '#b91c1c');
            $this->y += 16;
        }

        foreach ($plan->stages as $stage) {
            $this->ensureSpace(76);
            $this->y += 26;
            $stageProgress = $stage->tasks->filter(fn (PlanTask $t) => $t->isFinished())->count();
            $this->pdf->text(self::LEFT, $this->y, $stage->name, 12, true);
            $this->pdf->textRight(self::RIGHT, $this->y, __('report.stage_progress', ['finished' => $stageProgress, 'total' => $stage->tasks->count()]), 9, false, '#475569');
            $this->y += 8;
            $this->tableHeader();
            foreach ($stage->tasks as $task) {
                $this->taskRow($task, $plan, $today, $settings->due_soon_days);
            }
            if ($stage->tasks->isEmpty()) {
                $this->pdf->text(self::LEFT + 4, $this->y + 12, __('plans.stage_empty'), 9, false, '#64748b');
                $this->y += 18;
            }
        }

        $this->signatures();

        return $this->pdf->output();
    }

    private function tableHeader(): void
    {
        $this->pdf->rect(self::LEFT, $this->y, self::RIGHT - self::LEFT, 18, '#f1f5f9');
        $x = self::LEFT;
        foreach (self::COLUMNS as $key => $width) {
            $this->pdf->text($x + 4, $this->y + 12, __('report.columns.'.$key), 8, true, '#334155');
            $x += $width;
        }
        $this->y += 18;
    }

    private function taskRow(PlanTask $task, Plan $plan, CarbonImmutable $today, int $dueSoonDays): void
    {
        $status = $task->status($today, $dueSoonDays);
        $taskLines = $this->pdf->wrap($task->title, self::COLUMNS['task'] - 8, 9, true);
        $details = $task->kind->isScheduled() ? [$task->kind->label().($task->scheduled_at ? ', '.Format::dateTime($task->scheduled_at) : '')] : [];
        if ($task->completion_note) {
            $details[] = __('report.note', ['note' => $task->completion_note]);
        }
        $detailLines = [];
        foreach ($details as $detail) {
            array_push($detailLines, ...$this->pdf->wrap($detail, self::COLUMNS['task'] - 8, 8));
        }

        $cells = [
            'responsible' => $this->pdf->wrap($task->responsibleName(), self::COLUMNS['responsible'] - 8, 9),
            'due' => [Format::date($task->due_date)],
            'completed' => $task->completed_at
                ? [Format::date($task->completed_at), ...$this->pdf->wrap($task->completedBy->name ?? __('plans.removed_user'), self::COLUMNS['completed'] - 8, 8)]
                : [$status->label()],
            'confirmation' => match (true) {
                ! $task->requires_confirmation => [__('report.not_required')],
                $task->confirmed_at !== null => [Format::date($task->confirmed_at), ...$this->pdf->wrap($task->confirmedBy->name ?? __('plans.removed_user'), self::COLUMNS['confirmation'] - 8, 8)],
                default => [__('report.waiting')],
            },
        ];

        $lineCount = max(count($taskLines) + count($detailLines), ...array_map('count', array_values($cells)));
        $height = 8 + $lineCount * 11;
        if ($this->ensureSpace($height)) {
            $this->tableHeader();
        }

        $top = $this->y + 13;
        $x = self::LEFT + 4;
        foreach ($taskLines as $i => $line) {
            $this->pdf->text($x, $top + $i * 11, $line, 9, true);
        }
        foreach ($detailLines as $i => $line) {
            $this->pdf->text($x, $top + (count($taskLines) + $i) * 11, $line, 8, false, '#475569');
        }
        $x = self::LEFT + self::COLUMNS['task'];
        foreach ($cells as $key => $lines) {
            foreach ($lines as $i => $line) {
                $color = match (true) {
                    $key === 'completed' && $status === TaskStatus::Overdue => '#b91c1c',
                    $i > 0 => '#475569',
                    default => '#0f172a',
                };
                $bold = $key === 'completed' && $i === 0 && $task->completed_at === null;
                $this->pdf->text($x + 4, $top + $i * 11, $line, $i > 0 ? 8 : 9, $bold, $color);
            }
            $x += self::COLUMNS[$key];
        }
        $this->y += $height;
        $this->pdf->line(self::LEFT, $this->y, self::RIGHT, $this->y, '#e2e8f0');
    }

    private function signatures(): void
    {
        $this->ensureSpace(110);
        $this->y += 30;
        $this->pdf->text(self::LEFT, $this->y, __('report.sign_off'), 12, true);
        $this->y += 14;
        foreach ($this->pdf->wrap(__('report.sign_off_text'), self::RIGHT - self::LEFT, 9) as $line) {
            $this->pdf->text(self::LEFT, $this->y, $line, 9, false, '#475569');
            $this->y += 12;
        }
        $this->y += 34;
        foreach ([__('report.signature_employee'), __('report.signature_supervisor')] as $column => $label) {
            $x = self::LEFT + $column * 260;
            $this->pdf->line($x, $this->y, $x + 220, $this->y, '#64748b');
            $this->pdf->text($x, $this->y + 12, $label, 8, false, '#475569');
        }
    }

    /** Starts a new page if less than $height is left. Returns true when a page was added. */
    private function ensureSpace(float $height): bool
    {
        if ($this->y + $height <= self::BOTTOM) {
            return false;
        }
        $this->pdf->addPage();
        $this->y = 50;

        return true;
    }
}
