@props([
    'rows',
    'action' => 'show',
    'selected' => '',
])

{{-- Barre orizzontali cliccabili: il nome e il valore sono scritti, la barra aiuta solo il confronto.
     rows: [{ name, value, text, note }] --}}
@php
    $max = max([1, ...array_column($rows, 'value')]);
@endphp
<div class="vstack gap-1">
    @foreach ($rows as $row)
        <button type="button" class="btn btn-link text-reset text-decoration-none text-start p-1 w-100 {{ $row['name'] === $selected ? 'bg-body-tertiary' : '' }}"
            wire:key="bar-{{ md5($row['name']) }}" wire:click="{{ $action }}(@js($row['name']))" title="Mostra i movimenti">
            <span class="d-flex justify-content-between gap-3">
                <span class="text-break text-decoration-underline">{{ $row['name'] }}</span>
                <span class="text-nowrap"><strong>{{ $row['text'] }}</strong>@if (! empty($row['note'])) <span class="small text-body-secondary">{{ $row['note'] }}</span>@endif</span>
            </span>
            <span class="d-block rounded-1 bg-body-secondary mt-1" style="height: .5rem" aria-hidden="true">
                <span class="d-block h-100 rounded-1 bg-primary" style="width: {{ number_format(max($row['value'], 0) / $max * 100, 2, '.', '') }}%"></span>
            </span>
        </button>
    @endforeach
</div>
