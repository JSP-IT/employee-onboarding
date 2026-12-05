@props(['status'])
<span {{ $attributes->merge(['class' => 'badge '.$status->badgeClass()]) }}><span aria-hidden="true">{{ $status->icon() }}</span> {{ $status->label() }}</span>
