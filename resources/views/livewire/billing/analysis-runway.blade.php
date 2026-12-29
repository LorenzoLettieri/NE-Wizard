{{-- "Quanto resistiamo": per quanto bastano i soldi e quanto serve per stare in pari --}}
@php
    use App\Domain\Billing\Cents;
    use App\Support\Billing\Wording;
@endphp
@if ($averages->isEmpty())
    <p style="margin-top: 20px">Servono i movimenti della banca: carica un estratto conto da «Importa».</p>
@else
    @php
        $months = array_keys($averages->months);
        $count = count($months);
        $difference = $averages->averageIncome - $averages->averageCosts;
        $income = array_map(fn (array $month) => $month['income'], $averages->months);
        $costs = array_map(fn (array $month) => $month['costs'], $averages->months);
    @endphp
    <h2 style="margin: 22px 0 0">Per quanto bastano i soldi sul conto</h2>
    <p class="muted" style="margin: 4px 0 0">Se da oggi nessun cliente pagasse.</p>
    <div class="tiles" style="grid-template-columns: repeat(auto-fit, minmax(230px, 1fr))">
        <div><span class="muted">Soldi sul conto</span><b>{{ $balance ? Cents::format($balance['cents']) : 'Da indicare' }}</b><span class="muted">{{ $balance ? 'Saldo al '.Wording::date($balance['on']) : 'Scrivi la giacenza in «Entrate e uscite»' }}</span></div>
        @foreach (['Pagando tutto' => $daysPayingAll, 'Pagando solo i costi fissi' => $daysPayingFixed] as $title => $days)
            <div><span class="muted">{{ $title }}</span><b @class(['negative' => $days !== null && $days < 30])>{{ $days === null ? 'Non disponibile' : ($days > 365 ? 'Più di un anno' : 'Circa '.Wording::days($days)) }}</b><span class="muted">{{ $days > 0 && $days <= 365 ? 'Fino al '.Wording::date($balance['on']->addDays($days)) : '' }}</span></div>
        @endforeach
    </div>

    <h2 style="margin: 32px 0 0">Quanto serve ogni mese per stare in pari</h2>
    <p class="muted" style="margin: 4px 0 0">{{ $count === 1 ? 'Dati di '.Wording::month($months[0]) : "Media di {$count} mesi, da ".Wording::month($months[0]).' a '.Wording::month($months[$count - 1]) }}.</p>
    <div class="tiles">
        <div><span class="muted">Da incassare al mese</span><b>{{ Cents::format($averages->averageCosts) }}</b><span class="muted">Pari a tutti i costi medi</span></div>
        <div><span class="muted">Di cui costi fissi</span><b>{{ Cents::format($averages->averageFixedCosts) }}</b><span class="muted">Si pagano anche senza lavoro</span></div>
        <div><span class="muted">Incassato in media</span><b>{{ Cents::format($averages->averageIncome) }}</b><span class="muted">Al mese</span></div>
        <div><span class="muted">{{ $difference < 0 ? 'Mancano ogni mese' : 'Avanzano ogni mese' }}</span><b @class(['negative' => $difference < 0])>{{ Cents::format(abs($difference)) }}</b><span class="muted">Incassato meno costi</span></div>
    </div>
    @if (! $averages->isReliable())
        <p class="warning">{{ $count === 1 ? 'È un solo mese' : "Sono solo {$count} mesi" }}: basta una spesa grande per spostare la media. Con almeno 6 mesi di estratti conto il risultato è affidabile.</p>
    @endif

    <div class="charts">
        <div class="span-2">
            <h2>Mese per mese</h2>
            @if ($count > 1)
                <div class="legend"><span><i></i>Incassato</span><span><i class="out"></i>Costi</span></div>
                <x-billing.columns :months="$months" :series="[['name' => 'Incassato', 'values' => $income], ['name' => 'Costi', 'values' => $costs, 'out' => true]]" />
            @endif
            <table class="stack" style="margin-top: 14px">
                <thead>
                    <tr><th>Mese</th><th class="num">Incassato</th><th class="num">Costi</th><th class="num">Differenza</th></tr>
                </thead>
                <tbody>
                    @foreach ($averages->months as $month => $flows)
                        <tr>
                            <td data-label="Mese">{{ Wording::month($month) }}</td>
                            <td data-label="Incassato" class="num">{{ Cents::format($flows['income']) }}</td>
                            <td data-label="Costi" class="num">{{ Cents::format($flows['costs']) }}</td>
                            <td data-label="Differenza" @class(['num', 'negative' => $flows['income'] < $flows['costs']])>{{ Cents::format($flows['income'] - $flows['costs']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="span-2">
            <h2>Quali costi sono fissi</h2>
            <p class="muted" style="margin: -6px 0 10px">Metti la spunta a quelli che paghi anche se il lavoro cala. I conti sopra si aggiornano subito.</p>
            <table>
                <thead>
                    <tr><th style="width: 70px">Fisso</th><th>Tipo di costo</th><th class="num">In media al mese</th></tr>
                </thead>
                <tbody>
                    @foreach ($averages->categories as $category)
                        <tr wire:key="fixed-{{ md5($category['name']) }}">
                            <td><input type="checkbox" wire:change="toggleFixedCost(@js($category['name']), $event.target.checked)" @checked($category['isFixed']) @disabled(! $canEdit) aria-label="{{ $category['name'] }} è un costo fisso"></td>
                            <td>{{ $category['name'] }}</td>
                            <td class="num">{{ Cents::format($category['average']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
    <p class="muted" style="margin-top: 20px">Conta i soldi usciti e entrati sul conto. I fondi comuni non sono tra i costi: sono un investimento.{{ $averages->incompleteMonths > 0 && $count < 12 ? ' I mesi incompleti non sono nella media.' : '' }}{{ $pendingCents ? ' I bonifici in attesa ('.Cents::format($pendingCents).") devono ancora uscire e riducono l'autonomia." : '' }}</p>
@endif
