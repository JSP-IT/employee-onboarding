@props(['name', 'label', 'type' => 'text', 'value' => null, 'hint' => null, 'required' => false, 'id' => null])
@php
    $id = $id ?? 'f-'.str_replace(['[', ']', '.'], '-', $name);
    $errorKey = str_replace(['[', ']'], ['.', ''], $name);
    $describedBy = trim(($hint ? $id.'-hint ' : '').($errors->has($errorKey) ? $id.'-error' : ''));
@endphp
<div {{ $attributes->only('class') }}>
    <label for="{{ $id }}" class="label">{{ $label }}@if ($required) <span class="text-red-700" aria-hidden="true">*</span>@endif</label>
    @if ($type === 'textarea')
        <textarea id="{{ $id }}" name="{{ $name }}" rows="{{ $attributes->get('rows', 4) }}" class="input"
                  @if ($required) required @endif @if ($describedBy) aria-describedby="{{ $describedBy }}" @endif
                  @error($errorKey) aria-invalid="true" @enderror {{ $attributes->except(['class', 'rows']) }}>{{ old($errorKey, $value) }}</textarea>
    @else
        <input id="{{ $id }}" type="{{ $type }}" name="{{ $name }}" value="{{ old($errorKey, $value) }}" class="input"
               @if ($required) required @endif @if ($describedBy) aria-describedby="{{ $describedBy }}" @endif
               @error($errorKey) aria-invalid="true" @enderror {{ $attributes->except('class') }}>
    @endif
    @if ($hint)
        <p id="{{ $id }}-hint" class="hint">{{ $hint }}</p>
    @endif
    @error($errorKey)
        <p id="{{ $id }}-error" class="field-error">{{ $message }}</p>
    @enderror
</div>
