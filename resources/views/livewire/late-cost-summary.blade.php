@php
    use App\Domain\Billing\Cents;
@endphp
<div class="card border-0 shadow-sm">
    <div class="card-body">
        <div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-3">
            <h2 class="h5 mb-0">Quanto costano i ritardi</h2>
            <div>
                <label class="form-label small mb-1" for="late-year">Anno</label>
                <select id="late-year" class="form-select form-select-sm" wire:model.live="year">
                    @foreach ($years as $option)
                        <option value="{{ $option }}">{{ $option }}</option>
                    @endforeach
                </select>
            </div>
        </div>

        @if ($totals['withoutRate'] || $ratesOutdated || ($totals['inflation'] === null && $cost->rows) || $cost->undatedCount)
            <div class="alert alert-warning">
                <ul class="mb-0">
                    @if ($totals['withoutRate'])
                        <li>{{ $totals['withoutRate'] === 1 ? 'Per 1 rata la mora non è calcolata' : 'Per '.$totals['withoutRate'].' rate la mora non è calcolata' }}: manca il tasso valido in quel periodo.</li>
                    @endif
                    @if ($ratesOutdated)
                        <li>L'ultimo tasso di mora ha più di sei mesi: controlla se è uscito quello nuovo.</li>
                    @endif
                    @if ($totals['inflation'] === null && $cost->rows)
                        <li>Il valore perso per l'inflazione non è calcolato: manca il tasso.</li>
                    @endif
                    @if ($cost->undatedCount)
                        <li>{{ $cost->undatedCount === 1 ? '1 rata non è contata' : $cost->undatedCount.' rate non sono contate' }}: manca la data del pagamento.</li>
                    @endif
                </ul>
                @if ($canEditRates && ($totals['withoutRate'] || $ratesOutdated || $totals['inflation'] === null))
                    <a class="alert-link" href="{{ route('fatture.impostazioni') }}">Aggiorna i tassi nelle impostazioni</a>
                @endif
            </div>
        @endif

        @if ($cost->rows)
            <div class="row g-3 mb-3">
                <div class="col-md-6">
                    <div class="border rounded-3 p-3 h-100">
                        <div class="text-body-secondary small">Valore perso per l'inflazione</div>
                        <div class="fs-4 fw-bold">{{ $totals['inflation'] === null ? 'Non calcolato' : Cents::format($totals['inflation']) }}</div>
                        @if ($inflationByState)
                            <div class="small text-body-secondary">Fatture non pagate {{ Cents::format($inflationByState['unpaid']) }}, pagate in ritardo {{ Cents::format($inflationByState['paid']) }}</div>
                        @endif
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="border rounded-3 p-3 h-100">
                        <div class="text-body-secondary small">Mora che si può chiedere ai clienti</div>
                        <div class="fs-4 fw-bold">{{ Cents::format($totals['interest'] + $totals['flat']) }}</div>
                        <div class="small text-body-secondary">Interessi {{ Cents::format($totals['interest']) }}, rimborso fisso {{ Cents::format($totals['flat']) }}</div>
                    </div>
                </div>
            </div>
            <div class="overflow-auto">
                <table class="table table-sm align-middle">
                    <thead><tr><th>Fattura</th><th>Cliente</th><th>Scadenza</th><th class="text-end">Giorni nel {{ $selectedYear }}</th><th class="text-end">Valore perso</th><th class="text-end">Interessi</th><th class="text-end">Fisso</th></tr></thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr>
                                <td>{{ $row['number'] }}</td>
                                <td>{{ $row['client'] }}</td>
                                <td class="text-nowrap">{{ $row['dueOn']->format('d/m/Y') }}</td>
                                <td class="text-end">{{ $row['days'] }}{{ $row['isPaid'] ? '' : ', non saldata' }}</td>
                                <td class="text-end text-nowrap">{{ $row['inflationCents'] === null ? '-' : Cents::format($row['inflationCents']) }}</td>
                                <td class="text-end text-nowrap">{{ $row['interestCents'] === null ? '-' : Cents::format($row['interestCents']) }}</td>
                                <td class="text-end text-nowrap">{{ $row['flatCents'] === 0 ? '-' : Cents::format($row['flatCents']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if (count($rows) < count($cost->rows))
                <button type="button" class="btn btn-sm btn-outline-secondary" wire:click="$set('showAll', true)">Mostra tutte le {{ count($cost->rows) }} rate</button>
            @endif
            <p class="small text-body-secondary mt-3 mb-0">
                Le due cifre non si sommano: la prima è una perdita, la seconda un importo che il cliente deve solo se glielo chiedete.
                Il rimborso fisso è di 40 € per fattura, nell'anno in cui inizia il ritardo. Fai controllare i conti al commercialista prima di chiedere la mora.
            </p>
        @else
            <p class="text-body-secondary mb-0">Nessun ritardo da contare nel {{ $selectedYear }}.</p>
        @endif
    </div>
</div>
