@props(['months', 'series', 'action' => null, 'hint' => ''])

{{--
    Colonne per mese. series: elenco di ['name' => ?, 'values' => [Y-m => centesimi], 'out' => bool].
    Con action i mesi che hanno un valore si possono cliccare: riceve il mese come argomento.
--}}
@php
    use App\Domain\Billing\Cents;
    use App\Support\Billing\Wording;

    $max = max(1, ...array_map(fn (array $item) => max([0, ...array_values($item['values'])]), $series));
    $isSingle = count($series) === 1;
@endphp
<div class="columns">
    @foreach ($months as $month)
        @php
            $tip = implode("\n", [Wording::month($month), ...array_map(fn (array $item) => (($item['name'] ?? null) ? $item['name'].': ' : '').Cents::format($item['values'][$month] ?? 0), $series)]);
            $isLink = $action !== null && ($series[0]['values'][$month] ?? 0) !== 0;
        @endphp
        @if ($isLink)
            <button type="button" class="column" wire:click="{{ $action }}('{{ $month }}')" data-tip="{{ $tip."\n".$hint }}" aria-label="{{ $tip }}">
        @else
            <div class="column" tabindex="0" data-tip="{{ $tip }}">
        @endif
            <span class="marks">
                @foreach ($series as $item)
                    @php
                        $value = $item['values'][$month] ?? 0;
                    @endphp
                    <i @class(['out' => $item['out'] ?? false]) style="height: {{ round($value / $max * 88, 2) }}%{{ $value === 0 ? '; min-height: 0' : '' }}"></i>
                @endforeach
            </span>
        @if ($isLink) </button> @else </div> @endif
    @endforeach
</div>
<div class="column-names">
    @foreach ($months as $month)
        <span>{{ Wording::shortMonth($month) }}@if ($isSingle)<br><b style="color: var(--ink); font-weight: 600">{{ number_format(($series[0]['values'][$month] ?? 0) / 100, 0, ',', '.') }}</b>@endif</span>
    @endforeach
</div>
