<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Reports\CompletionReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_completion_report_is_a_pdf_with_the_plan_and_its_tasks(): void
    {
        $this->travelTo('2026-12-10 12:00');
        Setting::current()->update(['organization_name' => 'Example Ltd']);
        $supervisor = $this->supervisor(['name' => 'Sam Supervisor']);
        $employee = $this->employee(['name' => 'Nora Näkki']);
        $plan = $this->plan($supervisor, $employee, ['job_title' => 'Accountant']);
        $this->actingAs($supervisor)->post(route('tasks.complete', $plan->tasks()->where('title', 'Prepare the workstation')->sole()), ['completion_note' => 'Desk (12)']);

        $response = $this->actingAs($supervisor)->get(route('plans.report', $plan));

        $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('attachment; filename="onboarding-report-nora-nakki.pdf"', (string) $response->headers->get('Content-Disposition'));
        $pdf = $response->getContent();
        $this->assertStringStartsWith('%PDF-1.4', $pdf);
        $text = $this->text($pdf);
        foreach (['Onboarding completion report', 'Example Ltd', 'Nora Näkki', 'Accountant', 'Sam Supervisor', '7 Dec 2026',
            'Prepare the workstation', 'Note: Desk \\(12\\)', 'Read the handbook', 'Overdue', 'Waiting', 'Not required',
            '1 of 3 tasks finished \(33 %\)', '2 tasks overdue', 'Page 1 of 1', 'Employee: signature and date'] as $expected) {
            $this->assertStringContainsString(mb_convert_encoding($expected, 'Windows-1252', 'UTF-8'), $text, $expected);
        }
    }

    public function test_the_report_follows_the_language_and_breaks_long_plans_onto_pages(): void
    {
        $this->travelTo('2026-12-10 12:00');
        $supervisor = $this->supervisor(['locale' => 'fi']);
        $tasks = [];
        for ($i = 1; $i <= 60; $i++) {
            $tasks[] = ["Tehtävä numero {$i} jolla on melko pitkä otsikko, joka rivittyy useammalle riville taulukossa", 'employee', $i % 20];
        }
        $plan = $this->plan($supervisor, null, [], $this->template('Pitkä', ['Vaihe' => $tasks]));

        $this->withSession(['locale' => 'fi']);
        $pdf = $this->actingAs($supervisor)->get(route('plans.report', $plan))->assertOk()->getContent();

        $text = $this->text($pdf);
        $this->assertStringContainsString(mb_convert_encoding('Perehdytysraportti', 'Windows-1252', 'UTF-8'), $text);
        $this->assertStringContainsString(mb_convert_encoding('Työntekijä: allekirjoitus ja päivämäärä', 'Windows-1252', 'UTF-8'), $text);
        preg_match('/\/Count (\d+)/', $pdf, $count);
        $this->assertGreaterThan(2, (int) $count[1]);
        $this->assertStringContainsString("Sivu {$count[1]} / {$count[1]}", $text);
    }

    public function test_an_empty_plan_still_renders(): void
    {
        $supervisor = $this->supervisor();
        $plan = $this->plan($supervisor);
        $plan->tasks()->delete();

        app()->setLocale('en');
        $pdf = (new CompletionReport)->render($plan->fresh(), $supervisor);

        $this->assertStringContainsString('No tasks in this stage.', $this->text($pdf));
    }

    /** The decompressed content of every page. */
    private function text(string $pdf): string
    {
        preg_match_all('/stream\n(.*?)\nendstream/s', $pdf, $matches);

        return implode("\n", array_map(fn (string $s) => (string) gzuncompress($s), $matches[1]));
    }
}
