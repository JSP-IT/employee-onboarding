@use('App\Support\Format')
@use('App\Booking\Failure')
@use('App\Documents\NewcomerDocuments')
{{-- The newcomer's expiring documents in Document Expiry Tracker (App\Documents\NewcomerDocuments). --}}
@php
    $docApp = NewcomerDocuments::appName();
    $canRemove = auth()->user()->can('update', $plan);
@endphp
<section id="documents" class="card card-body space-y-5" aria-labelledby="documents-heading" data-plan-documents>
    <div>
        <h2 id="documents-heading">{{ __('documents.title') }}</h2>
        <p class="mt-1 text-sm text-slate-600">{{ __('documents.intro', ['app' => $docApp]) }}</p>
    </div>

    @if ($plan->documents->isEmpty())
        <p class="text-sm text-slate-600">{{ __('documents.empty') }}</p>
    @else
        <ul class="divide-y divide-slate-200 rounded-lg border border-slate-200">
            @foreach ($plan->documents as $document)
                @php
                    $status = $document->statusOn($today);
                    $added = Format::date($document->added_at->setTimezone(config('app.timezone')));
                    [$badge, $icon] = match ($status) {
                        'valid' => ['task-done', '✓'],
                        'expiring' => ['task-due-soon', '!'],
                        'expired' => ['task-overdue', '✕'],
                        default => ['status-archived', '–'],
                    };
                @endphp
                <li class="flex flex-wrap items-center justify-between gap-3 px-4 py-3" data-plan-document="{{ $document->document_id }}">
                    <div class="min-w-0">
                        <p class="font-medium text-slate-900">
                            @if ($document->url)
                                <a href="{{ $document->url }}" target="_blank" rel="noopener noreferrer">{{ $document->title }} <span aria-hidden="true">↗</span><span class="sr-only"> ({{ __('documents.in_app', ['app' => $document->appName()]) }}, {{ __('workspace.new_tab') }})</span></a>
                            @else
                                {{ $document->title }}
                            @endif
                        </p>
                        <p class="text-sm text-slate-600">
                            @if ($document->expiry_on)
                                {{ __('documents.expires') }} <time datetime="{{ Format::iso($document->expiry_on) }}">{{ Format::date($document->expiry_on) }}</time>
                            @elseif ($status !== 'no_expiry')
                                {{ __('documents.no_expiry_date') }}
                            @endif
                            @if ($document->renewed_on)
                                · {{ __('documents.renewed') }} <time datetime="{{ Format::iso($document->renewed_on) }}">{{ Format::date($document->renewed_on) }}</time>
                            @endif
                        </p>
                        <p class="text-xs text-slate-600">{{ $document->addedBy ? __('documents.added_meta', ['app' => $document->appName(), 'date' => $added, 'name' => $document->addedBy->name]) : __('documents.added_meta_date', ['app' => $document->appName(), 'date' => $added]) }}</p>
                    </div>
                    <div class="flex flex-wrap items-center gap-3">
                        @if ($status !== null)
                            <span class="badge {{ $badge }}" data-document-status="{{ $status }}">
                                <span aria-hidden="true">{{ $icon }}</span> {{ __('documents.status.'.$status) }}
                            </span>
                        @endif
                        @if ($canRemove)
                            <form method="POST" action="{{ route('plan-documents.destroy', $document) }}" data-confirm="{{ __('documents.remove_confirm', ['app' => $document->appName()]) }}">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn btn-secondary btn-sm">{{ __('documents.remove') }}<span class="sr-only">: {{ $document->title }}</span></button>
                            </form>
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>
    @endif

    @if ($canAddDocuments && $documentTargets === null)
        <a href="{{ route('plans.show', ['plan' => $plan, 'document' => 'add']) }}#add-document" class="btn btn-secondary" data-add-document>{{ __('documents.add', ['app' => $docApp]) }}</a>
    @endif

    @if ($documentTargets !== null)
        @php
            $failure = session('document_failure');
            $name = $documentTargets->name;
            $oldKey = old('key');
            $formKey = is_string($oldKey) && preg_match(NewcomerDocuments::FORM_KEY, $oldKey) === 1 ? $oldKey : NewcomerDocuments::newFormKey();
            $signIn = $documentTargets->state === Failure::SIGN_IN || (is_array($failure) && $failure['state'] === Failure::SIGN_IN);
            $describe = fn (string $state) => match ($state) {
                Failure::FORBIDDEN => __('documents.errors.forbidden', ['app' => $name]),
                Failure::NOT_FOUND => __('documents.errors.not_found', ['app' => $name]),
                Failure::UNSUPPORTED => __('documents.errors.unsupported', ['app' => $name]),
                Failure::VALIDATION => __('documents.errors.validation', ['app' => $name]),
                Failure::KEY_REUSED => __('documents.errors.key_reused', ['app' => $name]),
                Failure::INVALID => __('documents.errors.invalid', ['app' => $name]),
                default => __('documents.errors.unreachable', ['app' => $name]),
            };
        @endphp
        <div id="add-document" tabindex="-1" data-focus-target class="space-y-4 border-t border-slate-200 pt-5 focus:outline-none" data-add-document-panel>
            <div>
                <h3 class="text-base font-semibold text-slate-900">{{ __('documents.add', ['app' => $name]) }}</h3>
                <p class="mt-1 text-sm text-slate-600">{{ __('documents.form.intro', ['app' => $name, 'name' => $plan->employee_name]) }}</p>
                <p class="mt-1 text-sm text-slate-600">{{ __('documents.form.visibility', ['app' => $name]) }}</p>
            </div>
            @if ($signIn)
                <div class="alert alert-warning" role="status">
                    {{ __('documents.errors.sign_in') }} <a href="{{ route('oidc.login', ['next' => route('plans.show', ['plan' => $plan, 'document' => 'add'], false)]) }}">{{ __('workspace.sign_in') }}</a>
                </div>
            @elseif (is_array($failure))
                <div class="alert alert-error" role="alert">
                    <p>{{ $describe($failure['state']) }}</p>
                    @if (($failure['issues'] ?? []) !== [])
                        <ul class="mt-1 list-disc pl-5">
                            @foreach ($failure['issues'] as $issue)
                                <li>{{ $issue }}</li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            @endif
            @if (! $signIn && $documentTargets->state !== NewcomerDocuments::OK)
                <p class="alert alert-warning" role="status">{{ $describe($documentTargets->state) }}</p>
            @elseif ($documentTargets->state === NewcomerDocuments::OK && ! $documentTargets->usable())
                <p class="text-sm">{{ __('documents.none_allowed', ['app' => $name]) }}</p>
            @endif
            @if ($documentTargets->usable())
                <form method="POST" action="{{ route('plans.documents.store', $plan) }}" class="space-y-4">
                    @csrf
                    <input type="hidden" name="key" value="{{ $formKey }}">
                    @error('key')
                        <p class="field-error">{{ $message }}</p>
                    @enderror
                    <x-field name="title" :label="__('documents.form.name')" :hint="__('documents.form.name_hint')" list="document-kinds" maxlength="200" required />
                    <datalist id="document-kinds">
                        @foreach (NewcomerDocuments::KINDS as $kind)
                            <option value="{{ __('documents.kinds.'.$kind) }}"></option>
                        @endforeach
                    </datalist>
                    <fieldset class="space-y-2" @error('target') aria-describedby="f-target-error" @enderror>
                        <legend class="label">{{ __('documents.form.category') }} <span class="text-red-700" aria-hidden="true">*</span></legend>
                        @foreach ($documentTargets->targets as $target)
                            <label class="flex items-start gap-2 text-sm text-slate-800">
                                <input type="radio" name="target" value="{{ $target['id'] }}" class="mt-1" required
                                       @checked(old('target') === $target['id'] || (old('target') === null && count($documentTargets->targets) === 1))>
                                <span>
                                    <span class="font-medium text-slate-900">{{ $target['title'] }}</span>
                                    @if ($target['detail'] !== '')
                                        <span class="block text-slate-600">{{ $target['detail'] }}</span>
                                    @endif
                                </span>
                            </label>
                        @endforeach
                        @error('target')
                            <p id="f-target-error" class="field-error">{{ $message }}</p>
                        @enderror
                    </fieldset>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <x-field name="identifier" :label="__('documents.form.identifier')" maxlength="200" />
                        <x-field name="expiry_date" type="date" :label="__('documents.form.expiry')" :hint="__('documents.form.expiry_hint')" />
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <button type="submit" class="btn btn-primary">{{ __('documents.form.submit') }}</button>
                        <a href="{{ route('plans.show', $plan) }}#documents" class="btn btn-secondary">{{ __('app.cancel') }}</a>
                    </div>
                </form>
            @else
                <a href="{{ route('plans.show', $plan) }}#documents" class="btn btn-secondary">{{ __('app.cancel') }}</a>
            @endif
        </div>
    @endif
</section>
