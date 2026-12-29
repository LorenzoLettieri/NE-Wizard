@props(['items', 'action', 'out' => false])

{{--
    Barre orizzontali, dalla più lunga. items: elenco di ['name', 'value', 'text', 'note' => ?, 'tip', 'faded' => bool].
    Un clic chiama action con il nome della barra.
--}}
@php
    $max = max([1, ...array_column($items, 'value')]);
@endphp
@foreach ($items as $item)
    <button type="button" @class(['bar', 'out' => $out]) wire:click="{{ $action }}(@js($item['name']))" data-tip="{{ $item['tip']."\nClicca per vedere il dettaglio" }}">
        <span>{{ $item['name'] }}</span>
        <span><i style="width: {{ round($item['value'] / $max * 100, 2) }}%{{ ($item['faded'] ?? false) ? '; opacity: .5' : '' }}"></i></span>
        <b>{{ $item['text'] }}@if ($item['note'] ?? null) <span class="muted">{{ $item['note'] }}</span>@endif</b>
    </button>
@endforeach
