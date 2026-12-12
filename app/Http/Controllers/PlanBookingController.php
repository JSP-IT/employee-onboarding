<?php

namespace App\Http\Controllers;

use App\Booking\Workspace;
use App\Enums\PlanStatus;
use App\Models\Plan;
use App\Models\PlanBooking;
use App\Oidc\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Booking a desk or room for a newcomer's first days from Office Booking, and cancelling such a booking, on the plan's
 * page (see App\Booking\Workspace). Only with single sign-on and SUITE_BOOKING_URL, for the people who may change the
 * plan, while it is in progress.
 */
class PlanBookingController extends Controller
{
    public function store(Request $request, Plan $plan, Workspace $workspace): RedirectResponse
    {
        $this->authorizeFor($plan);
        $data = $request->validate([
            'type' => ['required', Rule::in(Workspace::TYPES)],
            'resource' => ['required', 'string', 'regex:/^[A-Za-z0-9_.:-]{1,80}$/'],
            'dates' => ['required', 'array', 'min:1', 'max:'.Workspace::MAX_DAYS],
            'dates.*' => ['required', 'distinct', 'date_format:Y-m-d', 'after_or_equal:'.CarbonImmutable::today()->toDateString(), 'before:2100-01-01'],
        ]);

        $outcome = $workspace->book($request, $plan, $data['type'], $data['resource'], array_values(array_map('strval', $data['dates'])));

        return $this->back($plan)->with('workspace', $outcome);
    }

    public function destroy(Request $request, PlanBooking $booking, Workspace $workspace): RedirectResponse
    {
        $this->authorizeFor($booking->plan);
        if (! $booking->isActive()) {
            return $this->back($booking->plan);
        }

        $result = $workspace->cancel($request, $booking);

        return $this->back($booking->plan)->with('workspace_cancel', $result);
    }

    private function authorizeFor(Plan $plan): void
    {
        abort_unless(Settings::bookingEnabled(), 404);
        Gate::authorize('update', $plan);
        abort_unless($plan->status === PlanStatus::Active, 403);
    }

    private function back(Plan $plan): RedirectResponse
    {
        return redirect()->to(route('plans.show', $plan).'#workspace-result');
    }
}
