@php
    use App\Domain\Billing\Cents;

    $monthNames = ['Gennaio', 'Febbraio', 'Marzo', 'Aprile', 'Maggio', 'Giugno', 'Luglio', 'Agosto', 'Settembre', 'Ottobre', 'Novembre', 'Dicembre'];
    $hasData = $clients !== [] || $totals['collected'] > 0;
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
    </div>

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
    </div>

    @if ($emptyMonths || $missingNumbers || $undatedCount || $withoutTaxable)
        <div class="alert alert-warning">
            <strong>Da controllare</strong>
            <ul class="mb-0">
                @if ($emptyMonths)
                    <li>Mesi senza fatture emesse: {{ implode(', ', array_map(fn ($month) => mb_strtolower($monthNames[$month - 1]), $emptyMonths)) }}.</li>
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
            <p class="small text-body-secondary">Il fatturato segue la data della fattura, l'incassato quella del pagamento e comprende l'IVA.</p>
            @if ($hasData)
                <x-billing.chart label="Fatturato con IVA e incassato per mese nel {{ $selectedYear }}" :config="[
                    'type' => 'bar',
                    'categories' => array_map(fn ($name) => mb_substr($name, 0, 3), $monthNames),
                    'series' => [
                        ['name' => 'Fatturato con IVA', 'data' => array_map(fn ($month) => $month['total'] / 100, array_values($months))],
                        ['name' => 'Incassato', 'data' => array_map(fn ($month) => $month['collected'] / 100, array_values($months))],
                    ],
                ]" />
            @endif
            <div class="table-responsive">
                <table class="table table-sm mb-0">
                    <thead><tr><th scope="col">Mese</th><th scope="col" class="text-end">Senza IVA</th><th scope="col" class="text-end">IVA</th><th scope="col" class="text-end">Con IVA</th><th scope="col" class="text-end">Incassato</th></tr></thead>
                    <tbody>
                        @foreach ($months as $month => $row)
                            <tr>
                                <td>{{ $monthNames[$month - 1] }}</td>
                                @foreach (['taxable', 'vat', 'total', 'collected'] as $key)
                                    <td class="text-end">{{ $row[$key] === 0 ? '-' : Cents::format($row[$key]) }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot><tr class="fw-semibold"><td>Totale</td>@foreach (['taxable', 'vat', 'total', 'collected'] as $key)<td class="text-end">{{ Cents::format($totals[$key]) }}</td>@endforeach</tr></tfoot>
                </table>
            </div>
        </div>
    </div>

    <div class="card border-0 shadow-sm mb-4">
        <div class="card-body">
            <h2 class="h5">Per cliente</h2>
            <div class="table-responsive">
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
