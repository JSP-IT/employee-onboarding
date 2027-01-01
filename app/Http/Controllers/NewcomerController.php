<?php

namespace App\Http\Controllers;

use App\Models\Plan;
use App\Models\User;
use App\Newcomers\Newcomer;
use App\Newcomers\StaffNewcomers;
use App\Oidc\SessionTokens;
use App\Oidc\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * The new people of Staff Manager and the plans made for them (see App\Newcomers\StaffNewcomers). Only with single
 * sign-on and SUITE_NEWCOMERS_URL, for the people who make plans. A plan is made on the form for a new plan.
 */
class NewcomerController extends Controller
{
    public function index(Request $request, StaffNewcomers $staff): View
    {
        $user = $this->user($request);
        $list = $staff->list($request);
        $plans = StaffNewcomers::plans($list->people);
        $open = array_values(array_filter($list->people, fn (Newcomer $p) => ! $plans->has($p->id)));
        $unconnected = $open === [] ? collect() : StaffNewcomers::unconnected($user);

        return view('newcomers.index', [
            'list' => $list,
            'plans' => $plans,
            'alike' => collect($open)->mapWithKeys(fn (Newcomer $p) => [$p->id => StaffNewcomers::alike($p, $unconnected)]),
            'today' => CarbonImmutable::today(),
        ]);
    }

    /** How many new people have no plan, for the front page. 204 when nobody, and when it is not known. */
    public function count(Request $request, StaffNewcomers $staff): JsonResponse|Response
    {
        $this->user($request);
        if (! SessionTokens::has($request)) {
            return response()->noContent();
        }
        $people = $staff->list($request)->people;
        $count = count($people) - StaffNewcomers::plans($people)->count();

        return $count < 1 ? response()->noContent() : response()->json(['count' => $count, 'text' => trans_choice('newcomers.waiting', $count, ['count' => $count, 'app' => StaffNewcomers::appName()])]);
    }

    /** A plan that was made by hand is of this person. */
    public function connect(Request $request): RedirectResponse
    {
        $user = $this->user($request);
        $data = $request->validate(['newcomer' => ['required', 'string', 'max:4000'], 'plan' => ['required', 'integer']]);
        $source = Newcomer::open($data['newcomer'], $user);
        $plan = Plan::query()->findOrFail($data['plan']);
        Gate::authorize('manages', $plan);
        if ($source === null) {
            return redirect()->route('newcomers.index')->with('error', __('newcomers.stale_form'));
        }
        if ($plan->source_id !== null || StaffNewcomers::planFor($source['source_app'], $source['source_id']) !== null) {
            return redirect()->route('newcomers.index')->with('error', __('newcomers.already_connected'));
        }
        try {
            $plan->forceFill($source)->save();
        } catch (UniqueConstraintViolationException) {
            return redirect()->route('newcomers.index')->with('error', __('newcomers.already_connected'));
        }

        return redirect()->route('plans.show', $plan)->with('status', __('newcomers.connected', ['app' => StaffNewcomers::appName()]));
    }

    private function user(Request $request): User
    {
        abort_unless(Settings::newcomersEnabled(), 404);
        Gate::authorize('create', Plan::class);

        /** @var User */
        return $request->user();
    }
}
