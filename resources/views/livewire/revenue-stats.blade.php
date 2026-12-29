@php
    use App\Domain\Billing\Cents;

    $monthNames = ['Gennaio', 'Febbraio', 'Marzo', 'Aprile', 'Maggio', 'Giugno', 'Luglio', 'Agosto', 'Settembre', 'Ottobre', 'Novembre', 'Dicembre'];
    $hasCosts = $costs !== null && ! $costs['breakdown']->isEmpty();
    $hasData = $clients !== [] || $totals['collected'] > 0 || $hasCosts;
    // Con i costi il confronto utile è fatturato e costi; l'incassato resta nella tabella
    $second = $hasCosts
        ? ['name' => 'Costi sostenuti', 'data' => array_map(fn ($cents) => $cents / 100, $costs['months'])]
        : ['name' => 'Incassato', 'data' => array_map(fn ($month) => $month['collected'] / 100, array_values($months))];
    $names = fn (array $list) => implode(', ', array_map(fn ($month) => mb_strtolower($monthNames[$month - 1]), $list));
@endphp
<div class="my-3">
    <div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-4">
        <div>
            <label class="form-label" for="revenue-year">Anno</label>
            <select id="revenue-year" class="form-select" wire:model.live="year">
                @foreach ($years as $option)
                    <option value="{{ $option }}">{{ $option }}</option>
                @endforeach
            </select>
        </div>
        <p class="text-body-secondary small mb-0">Dati di gestione, non sostituiscono la contabilità ufficiale.</p>
        <x-billing.print-button />
    </div>
    <h2 class="h5 d-none d-print-block">Anno {{ $selectedYear }}</h2>

    <div class="row g-3 mb-4">
        @foreach ([
            ['Fatturato senza IVA', $totals['taxable']],
            ['IVA', $totals['vat']],
            ['Fatturato con IVA', $totals['total']],
            ['Incassato nell\'anno', $totals['collected']],
        ] as [$label, $cents])
            <div class="col-6 col-lg-3">
                <div class="card border-0 shadow-sm h-100"><div class="card-body">
                    <div class="text-body-secondary small">{{ $label }}</div>
                    <div class="fs-4 fw-bold">{{ Cents::format($cents) }}</div>
                </div></div>
            </div>
        @endforeach
        @if ($costs !== null)
            <div class="col-6 col-lg-3">
                <div class="card border-0 shadow-sm h-100"><div class="card-body">
                    <div class="text-body-secondary small">Costi sostenuti</div>
                    <div class="fs-4 fw-bold">{{ $hasCosts ? Cents::format($costs['breakdown']->costs) : 'Da caricare' }}</div>
                    <div class="text-body-secondary small">{{ $costs['lastOn'] ? 'Usciti dal conto fino al '.$costs['lastOn']->format('d/m/Y') : 'Servono gli estratti conto' }}</div>
                </div></div>
            </div>
        @endif
    </div>

    @if ($emptyMonths || $missingNumbers || $undatedCount || $withoutTaxable || ($costs !== null && ($costs['missingMonths'] || $costs['bankIncome'] > $totals['collected'])))
        <div class="alert alert-warning">
            <strong>Da controllare</strong>
            <ul class="mb-0">
                @if ($emptyMonths)
                    <li>Mesi senza fatture emesse: {{ $names($emptyMonths) }}.</li>
                @endif
                @if ($costs !== null && $costs['missingMonths'])
                    <li>Mancano i movimenti della banca di: {{ $names(array_map(fn ($index) => $index + 1, $costs['missingMonths'])) }}. I costi sono incompleti.</li>
                @endif
                @if ($costs !== null && $costs['bankIncome'] > $totals['collected'])
                    <li>In banca sono entrati {{ Cents::format($costs['bankIncome']) }}, più dell'incassato registrato: abbina gli incassi nella pagina <a class="alert-link" href="{{ route('tesoreria.movimenti') }}">Movimenti</a>.</li>
                @endif
                @if ($missingNumbers)
                    <li>Numeri che mancano nella serie: {{ implode(', ', array_slice($missingNumbers, 0, 20)) }}{{ count($missingNumbers) > 20 ? ' e altri' : '' }}.</li>
                @endif
                @if ($undatedCount)
                    <li>{{ $undatedCount === 1 ? '1 incasso' : $undatedCount.' incassi' }} senza data ({{ Cents::format($undatedCents) }}): non {{ $undatedCount === 1 ? 'compare' : 'compaiono' }} nell'incassato.</li>
                @endif
                @if ($withoutTaxable)
                    <li>{{ $withoutTaxable === 1 ? '1 fattura' : $withoutTaxable.' fatture' }} senza imponibile, fuori dal fatturato.</li>
                @endif
            </ul>
        </div>
    @endif

    <div class="card border-0 shadow-sm mb-4">
        <div class="card-body">
            <h2 class="h5">Mese per mese</h2>
            <p class="small text-body-secondary">
                Il fatturato segue la data della fattura, l'incassato quella del pagamento e comprende l'IVA.
                @if ($costs !== null) I costi sono i soldi usciti dal conto, IVA e F24 compresi: fatturato meno costi non è l'utile. @endif
                <span class="d-print-none">Clicca su un mese per vedere le sue fatture.</span>
            </p>
            @if ($hasData)
                <x-billing.chart :label="'Fatturato con IVA e '.mb_strtolower($second['name']).' per mese nel '.$selectedYear" :config="[
                    'type' => 'bar',
                    'categories' => array_map(fn ($name) => mb_substr($name, 0, 3), $monthNames),
                    'series' => [
                        ['name' => 'Fatturato con IVA', 'data' => array_map(fn ($month) => $month['total'] / 100, array_values($months))],
                        $second,
                    ],
                ]" />
            @endif
            <div class="overflow-auto">
                <table class="table table-sm mb-0">
                    <thead><tr><th scope="col">Mese</th><th scope="col" class="text-end">Senza IVA</th><th scope="col" class="text-end">IVA</th><th scope="col" class="text-end">Con IVA</th><th scope="col" class="text-end">Incassato</th>@if ($hasCosts)<th scope="col" class="text-end">Costi</th>@endif</tr></thead>
                    <tbody>
                        @foreach ($months as $month => $row)
                            <tr>
                                <td>@if ($row['total'] !== 0 || $row['taxable'] !== 0)<button type="button" class="btn btn-link p-0" wire:click="showMonth({{ $month }})">{{ $monthNames[$month - 1] }}</button>@else{{ $monthNames[$month - 1] }}@endif</td>
                                @foreach (['taxable', 'vat', 'total', 'collected'] as $key)
                                    <td class="text-end">{{ $row[$key] === 0 ? '-' : Cents::format($row[$key]) }}</td>
                                @endforeach
                                @if ($hasCosts)<td class="text-end">{{ $costs['months'][$month - 1] === 0 ? '-' : Cents::format($costs['months'][$month - 1]) }}</td>@endif
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot><tr class="fw-semibold"><td>Totale</td>@foreach (['taxable', 'vat', 'total', 'collected'] as $key)<td class="text-end">{{ Cents::format($totals[$key]) }}</td>@endforeach @if ($hasCosts)<td class="text-end">{{ Cents::format($costs['breakdown']->costs) }}</td>@endif</tr></tfoot>
                </table>
            </div>
        </div>
    </div>

    @if ($monthInvoices->isNotEmpty())
        @php $shownMonth = $monthInvoices->first()->issued_on->month; @endphp
        <x-billing.detail :title="'Fatture di '.mb_strtolower($monthNames[$shownMonth - 1]).' '.$selectedYear" :id="'month-'.$shownMonth" close="closeDetails">
            <table class="table table-sm mb-0">
                <thead><tr><th scope="col">Numero</th><th scope="col">Data</th><th scope="col">Cliente</th><th scope="col">Stato</th><th scope="col" class="text-end">Totale</th></tr></thead>
                <tbody>
                    @foreach ($monthInvoices as $invoice)
                        <tr><td>{{ $invoice->number }}</td><td class="text-nowrap">{{ $invoice->issued_on->format('d/m/Y') }}</td><td>{{ $invoice->counterparty_name }}</td><td>@include('invoices.status-badge', ['invoice' => $invoice])</td><td class="text-end text-nowrap">{{ Cents::format($invoice->signedCents('total_amount')) }}</td></tr>
                    @endforeach
                </tbody>
                <tfoot><tr class="fw-semibold"><td colspan="4">Somma</td><td class="text-end text-nowrap">{{ Cents::format($monthInvoices->sum(fn ($invoice) => $invoice->signedCents('total_amount'))) }}</td></tr></tfoot>
            </table>
        </x-billing.detail>
    @endif

    @if ($hasCosts)
        <div class="card border-0 shadow-sm mb-4"><div class="card-body">
            <h2 class="h5">Costi sostenuti per tipo</h2>
            <p class="small text-body-secondary d-print-none">Clicca su un tipo di costo per vedere tutti i movimenti e la somma.</p>
            <x-billing.bars action="showCosts" :selected="$costs['category']" :rows="array_map(fn ($row) => ['name' => $row['name'], 'value' => $row['total'], 'text' => Cents::format($row['total']), 'note' => number_format($row['share'], 1, ',', '.').'%'], $costs['breakdown']->categories)" />
            @if ($costs['investments'] > 0)
                <p class="small text-body-secondary mt-3 mb-0">Fuori dai costi perché sono investimenti: {{ Cents::format($costs['investments']) }}.</p>
            @endif
        </div></div>

        @if ($costs['transactions']->isNotEmpty())
            <x-billing.detail :title="$costs['category']" :id="'costs-'.md5($costs['category'])" close="closeDetails">
                <table class="table table-sm mb-0">
                    <thead><tr><th scope="col">Data</th><th scope="col">Descrizione della banca</th><th scope="col" class="text-end">Importo</th></tr></thead>
                    <tbody>
                        @foreach ($costs['transactions'] as $transaction)
                            <tr><td class="text-nowrap">{{ $transaction->booked_on->format('d/m/Y') }}</td><td class="text-break">{{ $transaction->description }}</td><td class="text-end text-nowrap">{{ Cents::format(-$transaction->cents()) }}</td></tr>
                        @endforeach
                    </tbody>
                    <tfoot><tr class="fw-semibold"><td colspan="2">Somma</td><td class="text-end text-nowrap">{{ Cents::format(-$costs['transactions']->sum(fn ($transaction) => $transaction->cents())) }}</td></tr></tfoot>
                </table>
            </x-billing.detail>
        @endif

        <div class="card border-0 shadow-sm mb-4"><div class="card-body">
            <h2 class="h5">Costi per mese e per tipo</h2>
            <x-billing.month-table :months="array_keys($costs['breakdown']->months)" :rows="$costs['breakdown']->categories" heading="Tipo di costo" />
        </div></div>
    @endif

    <div class="card border-0 shadow-sm mb-4">
        <div class="card-body">
            <h2 class="h5">Per cliente</h2>
            <div class="overflow-auto">
                <table class="table table-sm mb-0">
                    <thead><tr><th scope="col">Cliente</th><th scope="col" class="text-end">Documenti</th><th scope="col" class="text-end">Senza IVA</th><th scope="col" class="text-end">Con IVA</th><th scope="col" class="text-end">Quota</th></tr></thead>
                    <tbody>
                        @forelse ($clients as $client)
                            <tr>
                                <td>{{ $client['name'] }}</td>
                                <td class="text-end">{{ $client['documents'] }}</td>
                                <td class="text-end">{{ Cents::format($client['taxable']) }}</td>
                                <td class="text-end">{{ Cents::format($client['total']) }}</td>
                                <td class="text-end">{{ number_format($client['share'], 1, ',', '.') }}%</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="text-body-secondary">Nessuna fattura emessa nel {{ $selectedYear }}.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
