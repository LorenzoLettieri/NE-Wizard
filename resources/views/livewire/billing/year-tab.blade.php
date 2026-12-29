@php
    use App\Domain\Billing\Cents;
    use App\Support\Billing\Wording;

    $hasRevenue = ! $revenue->isEmpty();
    $costs = $bank['costs'] ?? null;
    $lastOn = $bank['lastOn'] ?? null;
    $costMonths = $costs === null ? [] : array_filter(array_map(fn (array $month) => $month['costs'], $costs->months));
    $bars = array_map(fn (array $category) => [
        'name' => $category['name'],
        'value' => $category['total'],
        'text' => Cents::format($category['total']),
        'note' => Wording::share($category['total'], $costs->costs),
        'tip' => "{$category['name']}\n".Cents::format($category['total']).', '.Wording::share($category['total'], $costs->costs)." dei costi\nMovimenti: {$category['count']}",
    ], $costs?->categories ?? []);
@endphp
<div>
    <x-billing.notice :text="$notice" :is-error="$noticeIsError" />

    <label style="width: 170px">Anno<select wire:model.live="year">
        @foreach ($years as $option)
            <option value="{{ $option }}">{{ $option }}</option>
        @endforeach
    </select></label>

    <div class="tiles" @if ($bank === null) style="grid-template-columns: repeat(auto-fit, minmax(230px, 1fr))" @endif>
        <div><span class="muted">Fatturato con IVA</span><b>{{ $hasRevenue ? Cents::format($revenue->total) : 'Da caricare' }}</b><span class="muted">{{ $hasRevenue ? Wording::invoices($revenue->invoiceCount()).($revenue->creditNotes ? ", note di credito tolte: {$revenue->creditNotes}" : '') : 'Servono le fatture emesse' }}</span></div>
        <div><span class="muted">Fatturato senza IVA</span><b>{{ $hasRevenue ? Cents::format($revenue->taxable) : 'Da caricare' }}</b><span class="muted">{{ $hasRevenue ? 'IVA: '.Cents::format($revenue->vat) : 'Servono le fatture emesse' }}</span></div>
        @if ($bank !== null)
            <div><span class="muted">Incassato dai clienti</span><b>{{ $lastOn ? Cents::format($bank['collected']) : 'Da caricare' }}</b><span class="muted">{{ $lastOn ? "Bonifici ricevuti: {$bank['collectedCount']}" : 'Servono gli estratti conto' }}</span></div>
            <div><span class="muted">Costi sostenuti</span><b>{{ $lastOn ? Cents::format($costs->costs) : 'Da caricare' }}</b><span class="muted">{{ $lastOn ? 'Usciti dal conto fino al '.Wording::date($lastOn) : 'Servono gli estratti conto' }}</span></div>
        @endif
    </div>
    @foreach ($warnings as $warning)
        <p class="warning">{{ $warning }}</p>
    @endforeach

    <div class="charts">
        @if ($hasRevenue)
            @php
                $revenueSeries = ['name' => 'Fatturato con IVA', 'values' => array_map(fn (int $cents) => max($cents, 0), $revenue->months)];
            @endphp
            <div class="span-2">
                @if ($bank !== null)
                    <h2>Fatturato con IVA e costi, mese per mese</h2>
                    <div class="legend"><span><i></i>Fatturato con IVA</span><span><i class="out"></i>Costi sostenuti</span></div>
                    <x-billing.columns :months="$months" :series="[$revenueSeries, ['name' => 'Costi sostenuti', 'values' => $costMonths, 'out' => true]]" />
                @else
                    <h2>Fatturato con IVA, mese per mese</h2>
                    <x-billing.columns :months="$months" :series="[$revenueSeries]" />
                @endif
            </div>
        @endif
        @if ($bars !== [])
            <div class="span-2">
                <h2>Costi sostenuti per tipo</h2>
                <x-billing.bars :items="$bars" action="openCategory" out />
            </div>
        @endif
        <div class="span-2">
            <h2>Riepilogo per mese</h2>
            <table class="stack">
                <thead>
                    <tr><th>Mese</th><th class="num">Fatturato con IVA</th>@if ($bank !== null)<th class="num">Incassato</th><th class="num">Costi sostenuti</th>@endif</tr>
                </thead>
                <tbody>
                    @foreach ($months as $month)
                        <tr>
                            <td data-label="Mese">{{ Wording::monthName($month) }}</td>
                            <td data-label="Fatturato" class="num">{{ isset($revenue->months[$month]) ? Cents::format($revenue->months[$month]) : '' }}</td>
                            @if ($bank !== null)
                                <td data-label="Incassato" class="num">{{ isset($bank['collectedMonths'][$month]) ? Cents::format($bank['collectedMonths'][$month]) : '' }}</td>
                                <td data-label="Costi" class="num">{{ isset($costMonths[$month]) ? Cents::format($costMonths[$month]) : '' }}</td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr style="font-weight: 600">
                        <td>Totale {{ $year }}</td>
                        <td data-label="Fatturato" class="num">{{ $hasRevenue ? Cents::format($revenue->total) : '' }}</td>
                        @if ($bank !== null)
                            <td data-label="Incassato" class="num">{{ $lastOn ? Cents::format($bank['collected']) : '' }}</td>
                            <td data-label="Costi" class="num">{{ $lastOn ? Cents::format($costs->costs) : '' }}</td>
                        @endif
                    </tr>
                </tfoot>
            </table>
        </div>
        @if ($bars !== [])
            <div class="span-2">
                <h2>Costi per mese e per tipo</h2>
                <x-billing.month-table :months="$months" :rows="$costs->categories" total />
            </div>
        @endif
    </div>
    <p class="muted" style="margin-top: 20px">Il fatturato conta le fatture con la data dell'anno, anche non ancora pagate.@if ($bank !== null) I costi contano i soldi usciti dal conto nell'anno, IVA compresa, F24 inclusi.{{ $bank['invested'] ? ' Non è tra i costi, perché è un investimento: fondi comuni, '.Cents::format($bank['invested']).'.' : '' }} La differenza tra i due non è l'utile: per quello chiedi al commercialista.@endif</p>

    @if ($bank !== null && $bank['categoryTransactions']->isNotEmpty())
        <x-billing.dialog close="openCategory(null)" wire:key="year-detail">
            <div class="inline between" style="align-items: flex-start; flex-wrap: nowrap">
                <div>
                    <h2 style="margin: 0">{{ $category }}</h2>
                    <p class="muted" style="margin: 4px 0 0">Uscite dal conto: {{ $bank['categoryTransactions']->count() }}</p>
                </div>
                <button type="button" wire:click="openCategory(null)">Chiudi</button>
            </div>
            <table class="stack" style="margin-top: 14px">
                <thead>
                    <tr><th>Data</th><th>Descrizione della banca</th><th class="num">Importo</th></tr>
                </thead>
                <tbody>
                    @foreach ($bank['categoryTransactions'] as $transaction)
                        <tr>
                            <td data-label="Data">{{ Wording::date($transaction->booked_on) }}</td>
                            <td data-label="Descrizione" style="overflow-wrap: anywhere">{{ $transaction->description }}</td>
                            <td data-label="Importo" class="num">{{ Cents::format(-$transaction->cents()) }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr style="font-weight: 600; font-size: 18px"><td>Somma</td><td></td><td data-label="Importo" class="num">{{ Cents::format(-$bank['categoryTransactions']->sum(fn ($transaction) => $transaction->cents())) }}</td></tr>
                </tfoot>
            </table>
        </x-billing.dialog>
    @endif
</div>
