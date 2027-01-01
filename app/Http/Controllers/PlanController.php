<?php

namespace App\Http\Controllers;

use App\Booking\Workspace;
use App\Documents\NewcomerDocuments;
use App\Enums\PlanStatus;
use App\Models\Plan;
use App\Models\Setting;
use App\Models\Template;
use App\Models\User;
use App\Newcomers\Newcomer;
use App\Newcomers\StaffNewcomers;
use App\Oidc\Settings;
use App\Onboarding\PlanBuilder;
use App\Onboarding\TaskCompletion;
use App\Support\Search;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PlanController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Plan::class);
        $user = $request->user();
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(['active', 'completed', 'archived', 'all'])],
            'q' => ['nullable', 'string', 'max:100'],
            'supervisor' => ['nullable', 'integer'],
        ]);
        $status = $filters['status'] ?? 'active';

        $plans = Plan::query()->visibleTo($user)->with(['tasks', 'supervisor'])
            ->when($status !== 'all', fn (Builder $q) => $q->where('status', $status))
            ->when($filters['q'] ?? null, fn (Builder $q, string $term) => $q->where(fn (Builder $w) => Search::orWhereContains($w, ['employee_name', 'job_title', 'team'], $term)))
            ->when($filters['supervisor'] ?? null, fn (Builder $q, int $id) => $q->where('supervisor_id', $id))
            ->orderBy($status === 'archived' ? 'archived_at' : 'start_date', $status === 'active' ? 'asc' : 'desc')
            ->paginate(20)->withQueryString();

        return view('plans.index', [
            'plans' => $plans,
            'status' => $status,
            'filters' => $filters,
            'supervisors' => $user->isAdmin() ? User::query()->supervisors()->pluck('name', 'id') : collect(),
            'today' => CarbonImmutable::today(),
            'counts' => Plan::query()->visibleTo($user)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status'),
        ]);
    }

    /** With `newcomer`, a person of Staff Manager, the form has their details and the plan is connected to them. */
    public function create(Request $request, StaffNewcomers $staff): View|RedirectResponse
    {
        Gate::authorize('create', Plan::class);
        /** @var User $user */
        $user = $request->user();
        $id = $request->query('newcomer');
        $newcomer = null;
        // A form that came back with a problem has what was typed, so the other app is not asked again.
        $sealed = $request->old('newcomer');
        $sealed = is_string($sealed) && (Newcomer::open($sealed, $user)['source_id'] ?? null) === $id ? $sealed : null;
        if (is_string($id) && $sealed === null && Settings::newcomersEnabled()) {
            $existing = StaffNewcomers::planFor(StaffNewcomers::APP, $id);
            if ($existing !== null) {
                return $this->existing($user, $existing);
            }
            $newcomer = $staff->list($request)->find($id);
            if ($newcomer === null) {
                // The list tells why: the app does not answer, or the person is not there any more.
                return redirect()->route('newcomers.index')->with('error', __('newcomers.not_found', ['app' => StaffNewcomers::appName()]));
            }
        }

        return view('plans.create', [
            'plan' => $newcomer !== null ? StaffNewcomers::draft($newcomer, $user)
                : new Plan(['start_date' => CarbonImmutable::today()->next(CarbonImmutable::MONDAY), 'supervisor_id' => $user->id]),
            'newcomer' => $newcomer,
            'sealed' => $sealed ?? $newcomer?->seal($user),
            'supervisorFound' => $newcomer !== null && StaffNewcomers::supervisor($newcomer) !== null,
            'templates' => Template::query()->active()->withCount('tasks')->orderBy('name')->get(),
        ] + $this->formOptions($user));
    }

    public function store(Request $request, PlanBuilder $builder): RedirectResponse
    {
        Gate::authorize('create', Plan::class);
        $data = $this->validated($request);
        $templateIds = $request->validate([
            'templates' => ['array', 'max:20'],
            'templates.*' => ['integer', Rule::exists('templates', 'id')->where('is_active', true)],
        ])['templates'] ?? [];
        // The templates are added in the order they are listed on the form.
        $templates = Template::query()->whereIn('id', $templateIds)->orderBy('name')->get();

        /** @var User $user */
        $user = $request->user();
        $source = null;
        if ($request->filled('newcomer')) {
            $sealed = $request->string('newcomer')->value();
            $source = Newcomer::open($sealed, $user) ?? throw ValidationException::withMessages(['newcomer' => __('newcomers.stale_form')]);
            $existing = StaffNewcomers::planFor($source['source_app'], $source['source_id']);
            if ($existing !== null) {
                return $this->existing($user, $existing);
            }
        }

        try {
            $plan = $builder->create($data, $templates, $user, $source);
        } catch (UniqueConstraintViolationException $e) {
            // The same person's form sent at the same time from another page: that one made the plan.
            $existing = $source === null ? null : StaffNewcomers::planFor($source['source_app'], $source['source_id']);

            return $existing === null ? throw $e : $this->existing($user, $existing);
        }

        return redirect()->route('plans.show', $plan)->with('status', $source === null ? __('plans.created') : __('newcomers.created', ['name' => $plan->employee_name]));
    }

    public function show(Request $request, Plan $plan, Workspace $workspace, NewcomerDocuments $documents): View
    {
        Gate::authorize('view', $plan);
        // A desk or room from Office Booking for the first days: asked before the plan is loaded, as it may change the
        // bookings.
        $booking = Workspace::allowed($request->user(), $plan) ? $workspace->panel($request, $plan) : Workspace::kept($request->user(), $plan);
        // The newcomer's documents in Document Expiry Tracker are brought up to date the same way, and `document=add`
        // opens the form to add one.
        $documents->refresh($request, $plan);
        $canAddDocuments = NewcomerDocuments::allowed($request->user(), $plan);
        $plan->load(['stages.tasks.responsibleUser', 'stages.tasks.completedBy', 'stages.tasks.confirmedBy', 'supervisor', 'employee', 'tasks', 'documents.addedBy']);
        foreach ($plan->stages as $stage) {
            foreach ($stage->tasks as $task) {
                $task->setRelation('plan', $plan);
            }
        }

        return view('plans.show', [
            'plan' => $plan,
            'progress' => $plan->progress(),
            'today' => CarbonImmutable::today(),
            'dueSoonDays' => Setting::current()->due_soon_days,
            'templates' => Gate::allows('update', $plan) ? Template::query()->active()->orderBy('name')->pluck('name', 'id') : collect(),
            'workspace' => $booking,
            'canAddDocuments' => $canAddDocuments,
            'documentTargets' => $canAddDocuments && $request->query('document') === 'add' ? $documents->targets($request) : null,
        ]);
    }

    public function edit(Request $request, Plan $plan): View
    {
        Gate::authorize('update', $plan);

        return view('plans.edit', ['plan' => $plan] + $this->formOptions($request->user(), $plan));
    }

    public function update(Request $request, Plan $plan): RedirectResponse
    {
        Gate::authorize('update', $plan);
        $data = $this->validated($request, $plan);
        $shift = $request->boolean('shift_deadlines');

        DB::transaction(function () use ($plan, $data, $shift) {
            $oldStart = $plan->start_date;
            $plan->update($data);
            $days = (int) $oldStart->diffInDays($plan->start_date, false);
            if ($shift && $days !== 0) {
                foreach ($plan->tasks()->whereNull('completed_at')->get() as $task) {
                    $task->update([
                        'due_date' => $task->due_date->addDays($days),
                        'scheduled_at' => $task->scheduled_at?->addDays($days),
                    ]);
                }
            }
        });

        return redirect()->route('plans.show', $plan)->with('status', __('plans.updated'));
    }

    /** Permanent deletion of the plan and everything recorded in it (administrators only). */
    public function destroy(Plan $plan): RedirectResponse
    {
        Gate::authorize('delete', $plan);
        $plan->delete();

        return redirect()->route('plans.index', ['status' => 'all'])->with('status', __('plans.deleted'));
    }

    public function addTemplate(Request $request, Plan $plan, PlanBuilder $builder): RedirectResponse
    {
        Gate::authorize('update', $plan);
        $id = $request->validate(['template_id' => ['required', 'integer', Rule::exists('templates', 'id')->where('is_active', true)]])['template_id'];

        DB::transaction(function () use ($plan, $builder, $id) {
            $builder->addTemplate($plan, Template::query()->findOrFail($id));
            TaskCompletion::refreshStatus($plan);
        });

        return redirect()->route('plans.show', $plan)->with('status', __('plans.template_added'));
    }

    public function archive(Plan $plan): RedirectResponse
    {
        Gate::authorize('archive', $plan);
        $plan->forceFill(['status' => PlanStatus::Archived, 'archived_at' => now()])->save();

        return redirect()->route('plans.show', $plan)->with('status', __('plans.archived'));
    }

    public function restore(Plan $plan): RedirectResponse
    {
        Gate::authorize('restore', $plan);
        $complete = $plan->load('tasks')->progress()->isComplete();
        $plan->forceFill([
            'status' => $complete ? PlanStatus::Completed : PlanStatus::Active,
            'archived_at' => null,
            'completed_at' => $complete ? ($plan->completed_at ?? now()) : null,
        ])->save();

        return redirect()->route('plans.show', $plan)->with('status', __('plans.restored'));
    }

    /** The person has a plan already: it opens, when the user may see it, and no other is made. */
    private function existing(User $user, Plan $plan): RedirectResponse
    {
        return $user->can('view', $plan)
            ? redirect()->route('plans.show', $plan)->with('status', __('newcomers.has_plan'))
            : redirect()->route('newcomers.index')->with('error', __('newcomers.has_plan_elsewhere'));
    }

    /** @return array<string, mixed> */
    private function formOptions(User $user, ?Plan $plan = null): array
    {
        $plan?->loadMissing('supervisor');
        $supervisors = User::query()->supervisors()->get();
        // Keep the current supervisor selectable even if their role has changed.
        if ($plan?->supervisor !== null && ! $supervisors->contains($plan->supervisor)) {
            $supervisors->push($plan->supervisor);
        }

        return [
            'supervisors' => $user->isAdmin() ? $supervisors->pluck('name', 'id') : collect([$user->id => $user->name]),
            'employees' => User::query()->where('is_active', true)->orderBy('name')->get()
                ->mapWithKeys(fn (User $u) => [$u->id => "{$u->name} ({$u->email})"]),
        ];
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Plan $plan = null): array
    {
        $user = $request->user();
        $data = $request->validate([
            'employee_name' => ['required', 'string', 'max:150'],
            'employee_user_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('is_active', true)],
            'job_title' => ['nullable', 'string', 'max:150'],
            'team' => ['nullable', 'string', 'max:150'],
            'start_date' => ['required', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'],
            'supervisor_id' => ['required', 'integer', Rule::exists('users', 'id')],
            'welcome_message' => ['nullable', 'string', 'max:2000'],
        ]);

        // Supervisors create and keep plans under their own supervision; administrators can choose.
        $allowed = $this->formOptions($user, $plan)['supervisors'];
        if (! $allowed->has((int) $data['supervisor_id'])) {
            throw ValidationException::withMessages(['supervisor_id' => __('plans.invalid_supervisor')]);
        }

        return $data;
    }
}
