{{-- "Dove vanno i soldi" --}}
@php
    use App\Domain\Billing\Cents;
    use App\Support\Billing\Wording;
@endphp
@if ($breakdown->isEmpty())
    <p style="margin-top: 20px">Nessun movimento in questo periodo. {{ $coverageText }}</p>
@else
    @php
        $months = array_keys($breakdown->months);
        $income = array_map(fn (array $month) => $month['income'], $breakdown->months);
        $costs = array_map(fn (array $month) => $month['costs'], $breakdown->months);
        $largest = $breakdown->categories[0] ?? null;
        $difference = $breakdown->income - $breakdown->costs;
        $bars = array_map(fn (array $category) => [
            'name' => $category['name'],
            'value' => $category['total'],
            'text' => Cents::format($category['total']),
            'note' => Wording::share($category['total'], $breakdown->costs),
            'tip' => "{$category['name']}\n".Cents::format($category['total']).', '.Wording::share($category['total'], $breakdown->costs)." delle uscite\nMovimenti: {$category['count']}",
        ], $breakdown->categories);
    @endphp
    <h2 style="margin: 22px 0 0">Entrate e uscite del conto {{ $periodText }}</h2>
    @if ($isBeyondLoaded)
        <p class="warning">Il periodo scelto va oltre i dati caricati: i movimenti della banca vanno dal {{ Wording::date($coverage[0]) }} al {{ Wording::date($coverage[1]) }}.</p>
    @endif
    <div class="tiles">
        <div><span class="muted">Entrate</span><b>{{ Cents::format($breakdown->income) }}</b><span class="muted">{{ $periodText }}</span></div>
        <div><span class="muted">Uscite</span><b>{{ Cents::format($breakdown->costs) }}</b><span class="muted">{{ $periodText }}</span></div>
        <div><span class="muted">Differenza</span><b>{{ Cents::format($difference) }}</b><span class="muted">{{ $difference < 0 ? 'Uscito più di quanto è entrato' : 'Entrato più di quanto è uscito' }}</span></div>
        <div><span class="muted">Voce più grande</span><b>{{ $largest['name'] ?? 'Nessuna uscita' }}</b>@if ($largest)<span class="muted">{{ Cents::format($largest['total']) }}, {{ Wording::share($largest['total'], $breakdown->costs) }}</span>@endif</div>
    </div>
    <div class="charts">
        <div class="span-2">
            <h2>Uscite per tipo di spesa</h2>
            <x-billing.bars :items="$bars" action="openDetail" out />
        </div>
        <div class="span-2">
            <h2>Entrate e uscite per mese</h2>
            @if (count($months) > 1)
                <div class="legend"><span><i></i>Entrate</span><span><i class="out"></i>Uscite</span></div>
                <x-billing.columns :months="$months" :series="[['name' => 'Entrate', 'values' => $income], ['name' => 'Uscite', 'values' => $costs, 'out' => true]]" />
            @endif
            <x-billing.month-table :months="$months" :rows="[['name' => 'Entrate', 'months' => $income], ['name' => 'Uscite', 'months' => $costs]]" />
        </div>
    </div>
    <p class="muted" style="margin-top: 20px">{{ $coverageText }} Il primo e l'ultimo mese possono essere incompleti.</p>

    @if ($detailTransactions->isNotEmpty())
        <x-billing.dialog close="openDetail(null)" wire:key="analysis-detail">
            <div class="inline between" style="align-items: flex-start; flex-wrap: nowrap">
                <div>
                    <h2 style="margin: 0">{{ $detail }}</h2>
                    <p class="muted" style="margin: 4px 0 0">Uscite dal conto dal {{ Wording::date($detailFrom) }} al {{ Wording::date($detailTo) }}: {{ $detailTransactions->count() }}</p>
                </div>
                <button type="button" wire:click="openDetail(null)">Chiudi</button>
            </div>
            <p style="font-size: 26px; font-weight: 600; margin: 12px 0">{{ Cents::format(-$detailTransactions->sum(fn ($transaction) => $transaction->cents())) }}</p>
            <table class="stack">
                <thead>
                    <tr><th>Data</th><th>Descrizione della banca</th><th class="num">Importo</th></tr>
                </thead>
                <tbody>
                    @foreach ($detailTransactions as $transaction)
                        <tr>
                            <td data-label="Data">{{ Wording::date($transaction->booked_on) }}</td>
                            <td data-label="Descrizione" style="overflow-wrap: anywhere">{{ $transaction->description }}</td>
                            <td data-label="Importo" class="num">{{ Cents::format(-$transaction->cents()) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-billing.dialog>
    @endif
@endif
