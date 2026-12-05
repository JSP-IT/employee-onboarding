{{-- Shared fields of the create and edit forms. --}}
<p class="alert alert-warning">{{ __('plans.privacy_note') }}</p>
<div class="grid gap-4 sm:grid-cols-2">
    <x-field name="employee_name" :label="__('plans.fields.employee_name')" :value="$plan->employee_name" required maxlength="150" autocomplete="off" class="sm:col-span-2" />
    <x-field name="job_title" :label="__('plans.fields.job_title')" :value="$plan->job_title" maxlength="150" />
    <x-field name="team" :label="__('plans.fields.team')" :value="$plan->team" maxlength="150" />
    <x-field name="start_date" type="date" :label="__('plans.fields.start_date')" :value="$plan->start_date?->toDateString()" required />
    <x-select name="supervisor_id" :label="__('plans.fields.supervisor')" :value="$plan->supervisor_id" :options="$supervisors->all()" required :hint="__('plans.fields.supervisor_hint')" />
    <x-select name="employee_user_id" :label="__('plans.fields.employee_user_id')" :value="$plan->employee_user_id" :options="$employees->all()"
              :placeholder="__('plans.fields.no_account')" :hint="__('plans.fields.employee_user_hint')" class="sm:col-span-2" />
    <x-field name="welcome_message" type="textarea" rows="4" :label="__('plans.fields.welcome_message')" :value="$plan->welcome_message" maxlength="2000"
             :hint="__('plans.fields.welcome_hint')" class="sm:col-span-2" />
</div>
