{{-- "Quanto ci costano i ritardi" --}}
@php
    use App\Domain\Billing\Cents;
    use App\Support\Billing\BillingClock;
    use App\Support\Billing\Wording;

    $sum = fn (array $rows, string $field): int => array_sum(array_column($rows, $field));
    $lostUnpaid = $sum($lateCost->unpaid, 'lost');
    $lostPaidLate = $sum($lateCost->paidLate, 'lost');
@endphp
@if (! $hasLate)
    <h2 style="margin: 44px 0 8px">Quanto ci costano i ritardi</h2>
    <p>Ora non ci sono fatture scadute. Quando un cliente non paga in tempo, qui leggi quanto si perde per ogni fattura e il totale dell'anno. Per vederlo, inserisci le fatture in «Emesse».</p>
@else
    <h2 style="margin: 44px 0 12px">Quanto ci costano i ritardi</h2>
    <div class="fields" style="grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); margin-bottom: 6px">
        <label>Anno<select wire:change="$set('lateYear', $event.target.value)">
            @foreach ($lateYears as $option)
                <option value="{{ $option }}" @selected($option === $selectedLateYear)>{{ $option }}</option>
            @endforeach
        </select></label>
        <label>Inflazione % all'anno<input inputmode="decimal" wire:model.live.debounce.400ms="inflation" @disabled(! $canEdit)></label>
        <label>Interessi di mora % all'anno<input inputmode="decimal" wire:model.live.debounce.400ms="lateInterest" @disabled(! $canEdit)></label>
    </div>
    <p class="muted" style="margin: 0 0 14px">Tassi di partenza: inflazione Istat di novembre 2026, mora tra aziende valida fino al 31/12/2026. La mora cambia a gennaio e a luglio: aggiornala qui. Se per aspettare i pagamenti usate il fido, al posto dell'inflazione scrivi il tasso della banca.</p>

    @if ($lateCost->unpaid === [])
        <p>Nel {{ $selectedLateYear }} non ci sono fatture scadute e non pagate.</p>
    @endif
    @foreach (['Scadute e non pagate' => $lateCost->unpaid, 'Pagate in ritardo' => $lateCost->paidLate] as $title => $lateRows)
        @continue($lateRows === [])
        <h3 style="font-size: 17px; margin: 22px 0 4px">{{ $title }}</h3>
        <table class="stack">
            <thead>
                <tr><th>Fattura</th><th>Cliente</th><th>Ritardo nel {{ $selectedLateYear }}</th><th class="num">Importo</th><th class="num">Perso</th><th class="num">Mora da chiedere</th></tr>
            </thead>
            <tbody>
                @foreach ($lateRows as $row)
                    <tr>
                        <td data-label="Fattura">{{ $row['due']->number }}<div class="muted">scaduta il {{ Wording::date($row['due']->dueOn) }}</div></td>
                        <td data-label="Cliente">{{ $row['due']->client }}</td>
                        <td data-label="Ritardo">{{ Wording::days($row['days']) }}@if ($row['due']->paidOn)<div class="muted">pagata il {{ Wording::date($row['due']->paidOn) }}</div>@endif</td>
                        <td data-label="Importo" class="num">{{ Cents::format($row['due']->cents) }}</td>
                        <td data-label="Perso" class="num negative">{{ Cents::format($row['lost']) }}</td>
                        <td data-label="Mora" class="num">{{ Cents::format($row['interest']) }}</td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr style="font-weight: 600; font-size: 18px">
                    <td>Totale</td><td></td><td></td>
                    <td data-label="Importo" class="num">{{ Cents::format(array_sum(array_map(fn (array $row) => $row['due']->cents, $lateRows))) }}</td>
                    <td data-label="Perso" class="num negative">{{ Cents::format($sum($lateRows, 'lost')) }}</td>
                    <td data-label="Mora" class="num">{{ Cents::format($sum($lateRows, 'interest')) }}</td>
                </tr>
            </tfoot>
        </table>
    @endforeach

    <div class="tiles" style="grid-template-columns: repeat(auto-fit, minmax(230px, 1fr)); margin-top: 26px">
        <div><span class="muted">Perso per fatture non pagate</span><b class="negative">{{ Cents::format($lostUnpaid) }}</b><span class="muted">Fatture: {{ count($lateCost->unpaid) }}</span></div>
        <div><span class="muted">Perso per pagamenti in ritardo</span><b>{{ Cents::format($lostPaidLate) }}</b><span class="muted">Fatture: {{ count($lateCost->paidLate) }}</span></div>
        <div class="main"><span class="muted">Totale perso nel {{ $selectedLateYear }}</span><b>{{ Cents::format($lostUnpaid + $lostPaidLate) }}</b><span class="muted">{{ $selectedLateYear === BillingClock::today()->year ? 'Fino a oggi' : 'In tutto l\'anno' }}</span></div>
    </div>
    <p class="muted">«Perso» è quanto valore ha tolto l'inflazione dal giorno dopo la scadenza. «Mora da chiedere» sono gli interessi di legge più 40 € fissi per fattura: il cliente li deve, ma dovete chiederli voi. Le due cifre non si sommano.{{ $undatedPayments ? " Non contate: {$undatedPayments} fatture segnate come incassate senza un bonifico collegato, perché manca la data." : '' }} Prima di chiedere la mora fai controllare i conti al commercialista.</p>
@endif
