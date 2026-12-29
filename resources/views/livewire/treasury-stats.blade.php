@php
    use App\Domain\Billing\Cents;
    use Carbon\CarbonImmutable;

    $monthName = fn (string $month, string $format = 'F Y') => CarbonImmutable::parse($month.'-01')->locale('it')->translatedFormat($format);
    $days = fn (?int $days) => match (true) {
        $days === null => 'Non noto',
        $days > 365 => 'Più di un anno',
        $days === 1 => '1 giorno',
        default => "{$days} giorni",
    };
    $until = fn (?int $days) => $balance['on'] && $days > 0 && $days <= 365 ? 'Fino al '.$balance['on']->addDays($days)->format('d/m/Y') : null;
    $months = array_keys($averages->months);
    $difference = $averages->averageIncome - $averages->averageCosts;
@endphp
<div class="my-3">
    <div class="text-end mb-2"><x-billing.print-button /></div>
    @if ($averages->isEmpty())
        <div class="alert alert-info">Servono i movimenti della banca: importa un estratto conto dalla pagina <a class="alert-link" href="{{ route('tesoreria.movimenti') }}">Movimenti</a>.</div>
    @else
        <p class="text-body-secondary">
            {{ count($months) === 1 ? 'Dati di '.$monthName($months[0]) : 'Medie di '.count($months).' mesi, da '.$monthName($months[0]).' a '.$monthName(end($months)) }}.
            @if ($averages->incompleteMonths)
                {{ $averages->incompleteMonths === 1 ? 'Un mese caricato solo in parte è escluso' : $averages->incompleteMonths.' mesi caricati solo in parte sono esclusi' }}.
            @endif
            I giri tra conti propri e gli investimenti non sono contati.
        </p>
        @unless ($averages->isReliable())
            <div class="alert alert-warning">{{ count($months) === 1 ? 'C\'è un solo mese' : 'Ci sono solo '.count($months).' mesi' }} di dati: basta una spesa grande per spostare la media. Con almeno sei mesi il risultato è più affidabile.</div>
        @endunless

        <div class="card border-0 shadow-sm mb-4"><div class="card-body">
            <h2 class="h5">Per quanto bastano i soldi sul conto</h2>
            <p class="small text-body-secondary">Se da oggi nessun cliente pagasse.</p>
            <div class="row g-3">
                @foreach ([
                    ['Sul conto'.($balance['on'] ? ' al '.$balance['on']->format('d/m/Y') : ''), $balance['cents'] === null ? 'Non noto' : Cents::format($balance['cents'])],
                    ['Pagando tutto', $days($autonomy), $until($autonomy)],
                    ['Pagando solo i costi fissi', $averages->averageFixedCosts === 0 ? 'Nessun costo fisso' : $days($fixedAutonomy), $until($fixedAutonomy)],
                ] as $tile)
                    <div class="col-12 col-md-4"><div class="border rounded-3 p-3 h-100"><div class="small text-body-secondary">{{ $tile[0] }}</div><div class="fs-4 fw-bold">{{ $tile[1] }}</div>@if (! empty($tile[2]))<div class="small text-body-secondary">{{ $tile[2] }}</div>@endif</div></div>
                @endforeach
            </div>
            @if ($pendingCents > 0)
                <p class="small text-body-secondary mt-3 mb-0">I bonifici in attesa ({{ Cents::format($pendingCents) }}) devono ancora uscire e riducono questi giorni.</p>
            @endif
        </div></div>

        <div class="card border-0 shadow-sm mb-4"><div class="card-body">
            <h2 class="h5">Quanto serve ogni mese per stare in pari</h2>
            <div class="row g-3 mb-3">
                @foreach ([
                    ['Costi medi al mese', $averages->averageCosts],
                    ['Di cui costi fissi', $averages->averageFixedCosts],
                    ['Incassato in media al mese', $averages->averageIncome],
                    [$difference < 0 ? 'Mancano ogni mese' : 'Avanzano ogni mese', abs($difference)],
                ] as [$label, $cents])
                    <div class="col-6 col-lg-3"><div class="border rounded-3 p-3 h-100"><div class="small text-body-secondary">{{ $label }}</div><div class="fs-5 fw-bold">{{ Cents::format($cents) }}</div></div></div>
                @endforeach
            </div>
            @if (count($months) > 1)
                <x-billing.chart label="Incassato e costi per mese" :config="[
                    'type' => 'bar',
                    'categories' => array_map(fn ($month) => $monthName($month, 'M y'), $months),
                    'series' => [
                        ['name' => 'Incassato', 'data' => array_map(fn ($row) => $row['income'] / 100, array_values($averages->months))],
                        ['name' => 'Costi', 'data' => array_map(fn ($row) => $row['costs'] / 100, array_values($averages->months))],
                    ],
                ]" />
            @endif
            <div class="overflow-auto">
                <table class="table table-sm mb-0">
                    <thead><tr><th scope="col">Mese</th><th scope="col" class="text-end">Incassato</th><th scope="col" class="text-end">Costi</th><th scope="col" class="text-end">Differenza</th></tr></thead>
                    <tbody>
                        @foreach ($averages->months as $month => $row)
                            <tr>
                                <td>{{ \Illuminate\Support\Str::ucfirst($monthName($month)) }}</td>
                                <td class="text-end">{{ Cents::format($row['income']) }}</td>
                                <td class="text-end">{{ Cents::format($row['costs']) }}</td>
                                <td class="text-end {{ $row['income'] < $row['costs'] ? 'text-danger' : '' }}">{{ Cents::format($row['income'] - $row['costs']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div></div>

        <div class="card border-0 shadow-sm mb-4"><div class="card-body">
            <h2 class="h5">Costi per categoria</h2>
            <p class="small text-body-secondary">
                I costi fissi si pagano anche se il lavoro cala.
                @if ($canEdit) Metti la spunta per segnarli: i conti sopra si aggiornano subito. Categorie e regole si cambiano nelle <a href="{{ route('fatture.impostazioni') }}">impostazioni</a>. @endif
            </p>
            <div class="overflow-auto">
                <table class="table table-sm mb-0">
                    <thead><tr><th scope="col">Categoria</th><th scope="col" class="text-end">Media al mese</th>@foreach ($months as $month)<th scope="col" class="text-end text-nowrap">{{ $monthName($month, 'M y') }}</th>@endforeach</tr></thead>
                    <tbody>
                        @forelse ($averages->categories as $category)
                            <tr>
                                <td wire:key="fixed-{{ md5($category['name']) }}">
                                    @if ($canEdit && $category['name'] !== \App\Domain\Treasury\CostBreakdown::NO_CATEGORY)
                                        <input type="checkbox" class="form-check-input me-1 d-print-none" aria-label="{{ $category['name'] }} è un costo fisso" wire:click="toggleFixed(@js($category['name']))" @checked($category['isFixed'])>
                                    @endif
                                    {{ $category['name'] }} @if ($category['isFixed'])<span class="badge rounded-pill text-bg-secondary">Fisso</span>@endif
                                </td>
                                <td class="text-end text-nowrap fw-semibold">{{ Cents::format($category['average']) }}</td>
                                @foreach ($category['months'] as $cents)
                                    <td class="text-end text-nowrap">{{ $cents === 0 ? '-' : Cents::format($cents) }}</td>
                                @endforeach
                            </tr>
                        @empty
                            <tr><td colspan="{{ count($months) + 2 }}" class="text-body-secondary">Nessuna uscita in questi mesi.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div></div>
    @endif

    <div class="card border-0 shadow-sm mb-4"><div class="card-body">
        <h2 class="h5">Dopo quanti giorni pagano i clienti</h2>
        @if ($collection['average'] === null)
            <p class="text-body-secondary mb-0">Si calcola dai movimenti abbinati alle fatture: nell'ultimo anno non ce ne sono.</p>
        @else
            <p>In media <strong>{{ $days($collection['average']) }}</strong> dalla data della fattura, su {{ $collection['payments'] === 1 ? '1 incasso abbinato' : $collection['payments'].' incassi abbinati' }} nell'ultimo anno.</p>
            <div class="overflow-auto">
                <table class="table table-sm mb-0">
                    <thead><tr><th scope="col">Cliente</th><th scope="col" class="text-end">Incassi</th><th scope="col" class="text-end">Giorni in media</th></tr></thead>
                    <tbody>
                        @foreach ($collection['clients'] as $client)
                            <tr><td>{{ $client['name'] }}</td><td class="text-end">{{ $client['payments'] }}</td><td class="text-end">{{ $client['average'] }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div></div>
</div>
