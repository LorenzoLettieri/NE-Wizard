@props(['months', 'rows', 'total' => false])

{{-- Importi per mese, al massimo gli ultimi dodici. rows: elenco di ['name', 'months' => [Y-m => centesimi]] --}}
@php
    use App\Domain\Billing\Cents;
    use App\Support\Billing\Wording;

    $months = array_slice($months, -12);
    $sum = fn (array $row): int => array_sum(array_map(fn (string $month) => $row['months'][$month] ?? 0, $months));
@endphp
<div class="scroll">
    <table>
        <thead>
            <tr><th>{{ $total ? 'Nome' : '' }}</th>@foreach ($months as $month)<th class="num">{{ Wording::shortMonth($month) }}</th>@endforeach<th class="num">Totale</th></tr>
        </thead>
        <tbody>
            @foreach ($rows as $row)
                <tr><td>{{ $row['name'] }}</td>@foreach ($months as $month)<td class="num">{{ ($row['months'][$month] ?? 0) ? Cents::format($row['months'][$month]) : '' }}</td>@endforeach<td class="num" style="font-weight: 600">{{ Cents::format($sum($row)) }}</td></tr>
            @endforeach
            @if ($total)
                <tr style="font-weight: 600"><td>Totale</td>@foreach ($months as $month)<td class="num">{{ Cents::format(array_sum(array_map(fn (array $row) => $row['months'][$month] ?? 0, $rows))) }}</td>@endforeach<td class="num">{{ Cents::format(array_sum(array_map($sum, $rows))) }}</td></tr>
            @endif
        </tbody>
    </table>
</div>
