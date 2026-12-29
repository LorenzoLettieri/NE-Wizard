{{-- "Clienti: quanto ci hanno pagato" e "Fornitori: quanto li abbiamo pagati" --}}
@php
    use App\Domain\Billing\Cents;
    use App\Support\Billing\Wording;

    $parties = $report->parties;
@endphp
@if ($parties === [])
    <p style="margin-top: 20px">Nessun {{ $isReceived ? 'incasso' : 'pagamento' }} in questo periodo. {{ $coverageText }}</p>
@else
    @php
        $months = array_keys($report->months);
        $topThree = array_slice($parties, 0, 3);
        $averageText = $isReceived ? 'Paga in media dopo ' : 'Pagato in media dopo ';
        $amountBars = array_map(fn (array $party) => [
            'name' => $party['name'],
            'value' => $party['total'],
            'text' => Cents::format($party['total']),
            'tip' => "{$party['name']}\n".Cents::format($party['total']).', '.Wording::share($party['total'], $report->total)." del totale\n"
                .($isReceived ? 'Bonifici ricevuti: ' : 'Pagamenti: ').$party['count']
                .($party['days'] === null ? '' : "\n{$averageText}{$party['days']} giorni".($party['isEstimated'] ? ' (stima)' : '')),
        ], $parties);
        $timed = array_values(array_filter($parties, fn (array $party) => $party['days'] !== null));
        usort($timed, fn (array $a, array $b) => $b['days'] <=> $a['days']);
        $dayBars = array_map(fn (array $party) => [
            'name' => $party['name'],
            'value' => $party['days'],
            'text' => "{$party['days']} gg",
            'note' => $party['isEstimated'] ? 'stima' : null,
            'faded' => $party['isEstimated'],
            'tip' => "{$party['name']}\n".($party['isEstimated'] ? 'Stima: circa ' : '')."{$party['days']} giorni in media\nFatture considerate: {$party['daysCount']}"
                .($party['isEstimated'] ? "\nLa causale non riporta la data della fattura" : ''),
        ], $timed);
        $untimed = implode(', ', array_column(array_filter($parties, fn (array $party) => $party['days'] === null), 'name'));
    @endphp
    <h2 style="margin: 22px 0 0">{{ $isReceived ? 'Incassi dai clienti' : 'Pagamenti ai fornitori' }} {{ $periodText }}</h2>
    @if ($isBeyondLoaded)
        <p class="warning">Il periodo scelto va oltre i dati caricati: i movimenti della banca vanno dal {{ Wording::date($coverage[0]) }} al {{ Wording::date($coverage[1]) }}.</p>
    @endif
    <div class="tiles">
        <div><span class="muted">{{ $isReceived ? 'Incassato' : 'Pagato' }}</span><b>{{ Cents::format($report->total) }}</b><span class="muted">{{ $periodText }}<br>{{ $isReceived ? 'Bonifici' : 'Pagamenti' }}: {{ $report->count }}</span></div>
        <div><span class="muted">{{ $isReceived ? 'Primo cliente' : 'Primo fornitore' }}</span><b>{{ $parties[0]['name'] }}</b><span class="muted">{{ Cents::format($parties[0]['total']) }}, {{ Wording::share($parties[0]['total'], $report->total) }}</span></div>
        <div><span class="muted">Peso dei primi tre</span><b>{{ Wording::share(array_sum(array_column($topThree, 'total')), $report->total) }}</b><span class="muted">{{ implode(', ', array_column($topThree, 'name')) }}</span></div>
        <div><span class="muted">{{ $isReceived ? 'Giorni medi per incassare' : 'Giorni medi per pagare' }}</span><b>{{ $report->averageDays ?? 'Non disponibile' }}</b><span class="muted">{{ $report->averageDays === null ? 'Servono le date delle fatture' : "Su {$report->daysCount} fatture".($report->estimatedCount ? ", di cui {$report->estimatedCount} con data stimata" : ' con data nota') }}</span></div>
    </div>

    <div class="charts">
        <div @class(['span-2' => $timed === []])>
            <h2>{{ $isReceived ? 'Quanto ha pagato ogni cliente' : 'Quanto abbiamo pagato a ogni fornitore' }}</h2>
            <x-billing.bars :items="$amountBars" action="openDetail" :out="! $isReceived" />
        </div>
        @if ($timed !== [])
            <div>
                <h2>{{ $isReceived ? 'Dopo quanti giorni pagano' : 'Dopo quanti giorni paghiamo' }}</h2>
                <x-billing.bars :items="$dayBars" action="openDetail" :out="! $isReceived" />
                <p class="muted">Dalla data della fattura al bonifico.{{ $report->estimatedCount ? ' «Stima»: il cliente non scrive la data, quindi la ricavo dalle fatture con numero vicino.' : '' }}{{ $untimed === '' ? '' : ' Senza data: '.rtrim($untimed, '.').'.' }}</p>
            </div>
        @endif
        @if (count($months) > 1)
            <div class="span-2">
                <h2>{{ $isReceived ? 'Incassi' : 'Pagamenti' }} per mese, in euro</h2>
                <x-billing.columns :months="$months" :series="[['values' => $report->months, 'out' => ! $isReceived]]" />
            </div>
        @endif
        <div class="span-2">
            <h2>Dettaglio per mese</h2>
            <x-billing.month-table :months="$months" :rows="$parties" total />
        </div>
    </div>
    <p class="muted" style="margin-top: 20px">{{ $coverageText }}{{ $isReceived && count($months) < 2 ? " Per vedere l'andamento nel tempo carica gli estratti conto dei mesi precedenti." : '' }}{{ $report->unverifiedCount ? " Pagamenti precedenti, contati dalla ricevuta e non verificati in banca: {$report->unverifiedCount}." : '' }}{{ $openCount ? " Fatture ancora da incassare: {$openCount}, per ".Cents::format($openCents).'.' : '' }}</p>

    @if ($detailMovements !== [])
        <x-billing.dialog close="openDetail(null)" wire:key="analysis-detail">
            <div class="inline between" style="align-items: flex-start; flex-wrap: nowrap">
                <div>
                    <h2 style="margin: 0">{{ $detail }}</h2>
                    <p class="muted" style="margin: 4px 0 0">{{ $isReceived ? 'Bonifici ricevuti' : 'Pagamenti fatti' }} dal {{ Wording::date($detailFrom) }} al {{ Wording::date($detailTo) }}: {{ count($detailMovements) }}</p>
                </div>
                <button type="button" wire:click="openDetail(null)">Chiudi</button>
            </div>
            <p style="font-size: 26px; font-weight: 600; margin: 12px 0">{{ Cents::format(array_sum(array_column($detailMovements, 'cents'))) }}</p>
            <table class="stack">
                <thead>
                    <tr><th>Data</th><th>{{ $isReceived ? 'Descrizione della banca' : 'Causale' }}</th><th>Fatture</th><th class="num">Importo</th>@if (! $isReceived)<th>Ricevuta</th>@endif</tr>
                </thead>
                <tbody>
                    @foreach ($detailMovements as $movement)
                        @php
                            $isEstimate = $movement->days === [];
                            $days = array_values(array_unique($isEstimate ? $movement->estimatedDays : $movement->days));
                        @endphp
                        <tr>
                            <td data-label="Data">{{ Wording::date($movement->on) }}</td>
                            <td data-label="Descrizione" style="overflow-wrap: anywhere">{{ $movement->description ?: 'Bonifico' }}@if ($movement->isUnverified)<div class="muted">Dalla ricevuta, non verificato in banca</div>@endif</td>
                            <td data-label="Fatture">{{ implode(', ', $movement->invoices) }}@if ($days !== [])<div class="muted">{{ count($isEstimate ? $movement->estimatedDays : $movement->days) > 1 ? 'pagate' : 'pagata' }} dopo {{ $isEstimate ? 'circa ' : '' }}{{ implode(' e ', $days) }} {{ $days === [1] ? 'giorno' : 'giorni' }}{{ $isEstimate ? ' (stima)' : '' }}</div>@endif</td>
                            <td data-label="Importo" class="num">{{ Cents::format($movement->cents) }}</td>
                            @if (! $isReceived)
                                <td data-label="Ricevuta">@if ($receipt = $receipts->get($movement->transferId))<a class="button" href="{{ route('media.download', $receipt) }}">PDF</a>@endif</td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-billing.dialog>
    @endif
@endif
