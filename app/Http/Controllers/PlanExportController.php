<?php

namespace App\Http\Controllers;

use App\Models\Plan;
use App\Onboarding\PersonalData;
use App\Reports\CompletionReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class PlanExportController extends Controller
{
    /** The completion report as a PDF. */
    public function report(Request $request, Plan $plan, CompletionReport $report): Response
    {
        Gate::authorize('report', $plan);
        $name = Str::slug(__('report.file_name').' '.$plan->employee_name).'.pdf';

        return response($report->render($plan, $request->user()), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
        ]);
    }

    /** Everything recorded about the plan, as JSON (administrators only). */
    public function data(Plan $plan): JsonResponse
    {
        Gate::authorize('export', $plan);

        return response()->json(['exported_at' => now()->toIso8601String(), 'plan' => PersonalData::plan($plan)], 200, [
            'Content-Disposition' => 'attachment; filename="onboarding-plan-'.$plan->id.'.json"',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
