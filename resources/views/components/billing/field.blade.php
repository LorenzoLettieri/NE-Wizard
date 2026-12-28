@props([
    'name',
    'label',
    'type' => 'text',
    'live' => false,
])

{{-- Campo dei form della Fatturazione: etichetta, controllo e messaggio di errore collegati tra loro --}}
@php
    $id = 'f-'.str_replace('.', '-', $name);
@endphp
<div {{ $attributes->only('class') }}>
    <label class="form-label" @if ($slot->isEmpty()) for="{{ $id }}" @endif>{{ $label }}</label>
    @if ($slot->isEmpty())
        <input type="{{ $type }}" id="{{ $id }}" class="form-control @error($name) is-invalid @enderror"
            @if ($live) wire:model.live.debounce.400ms="{{ $name }}" @else wire:model="{{ $name }}" @endif
            {{ $attributes->except('class') }}>
    @else
        {{ $slot }}
    @endif
    @error($name)
        <div class="text-danger small mt-1">{{ $message }}</div>
    @enderror
</div>
