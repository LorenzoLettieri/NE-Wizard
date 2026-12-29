@props([
    'months',
    'rows',
    'heading' => 'Nome',
])

{{-- Importi per nome e per mese, con i totali. rows: [{ name, months: { 'Y-m' => centesimi } }] --}}
@php
    use App\Domain\Billing\Cents;
    use Carbon\CarbonImmutable;

    // Oltre un anno la tabella non si legge più: restano i mesi più recenti
    $shown = array_slice($months, -12);
    $sum = fn (array $row) => array_sum(array_intersect_key($row['months'], array_flip($shown)));
@endphp
<div class="overflow-auto">
    <table class="table table-sm mb-0">
        <thead><tr><th scope="col">{{ $heading }}</th>@foreach ($shown as $month)<th scope="col" class="text-end text-nowrap">{{ CarbonImmutable::parse($month.'-01')->locale('it')->translatedFormat('M y') }}</th>@endforeach<th scope="col" class="text-end">Totale</th></tr></thead>
        <tbody>
            @foreach ($rows as $row)
                <tr>
                    <td>{{ $row['name'] }}</td>
                    @foreach ($shown as $month)<td class="text-end text-nowrap">{{ empty($row['months'][$month]) ? '-' : Cents::format($row['months'][$month]) }}</td>@endforeach
                    <td class="text-end text-nowrap fw-semibold">{{ Cents::format($sum($row)) }}</td>
                </tr>
            @endforeach
        </tbody>
        <tfoot><tr class="fw-semibold">
            <td>Totale</td>
            @foreach ($shown as $month)<td class="text-end text-nowrap">{{ Cents::format(array_sum(array_map(fn ($row) => $row['months'][$month] ?? 0, $rows))) }}</td>@endforeach
            <td class="text-end text-nowrap">{{ Cents::format(array_sum(array_map($sum, $rows))) }}</td>
        </tr></tfoot>
    </table>
</div>
@if (count($months) > count($shown))
    <p class="small text-body-secondary mt-2 mb-0">La tabella mostra gli ultimi 12 mesi del periodo.</p>
@endif
