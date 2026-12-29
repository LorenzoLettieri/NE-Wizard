{{-- "Mese per mese": quanto deve entrare in ogni mese dell'anno scelto --}}
@php
    use App\Domain\Billing\Cents;
    use App\Livewire\Billing\DuesTab;
    use App\Support\Billing\BillingClock;
    use App\Support\Billing\Wording;

    $selectedYear = $calendar['year'];
    $yearTotal = $calendar['totals']->sum();
    $yearCount = $calendar['months']->sum(fn ($dues) => $dues->count());
    $progressive = 0;
@endphp
<div class="inline" style="align-items: end; margin-bottom: 12px">
    <label style="width: 140px">Anno<select wire:change="$set('year', $event.target.value)">
        @foreach ($calendar['years'] as $option)
            <option value="{{ $option }}" @selected($option === $selectedYear)>{{ $option }}</option>
        @endforeach
    </select></label>
</div>
<div class="tiles">
    <div class="main"><span class="muted">Totale in scadenza nel {{ $selectedYear }}</span><b>{{ Cents::format($yearTotal) }}</b><span class="muted">Fatture: {{ $yearCount }}</span></div>
    <div><span class="muted">Mese con più incassi</span><b>{{ $calendar['bestMonth'] ? Wording::month($calendar['bestMonth']) : 'Nessuno' }}</b>@if ($calendar['bestMonth'])<span class="muted">{{ Cents::format($calendar['totals'][$calendar['bestMonth']]) }}</span>@endif</div>
    <div><span class="muted">Scadute prima del {{ $selectedYear }}</span><b @class(['negative' => $calendar['before']->isNotEmpty()])>{{ Cents::format(DuesTab::total($calendar['before'])) }}</b><span class="muted">Non comprese nel totale</span></div>
    <div><span class="muted">Senza scadenza</span><b>{{ Cents::format(DuesTab::total($undated)) }}</b><span class="muted">Fatture: {{ $undated->count() }}</span></div>
</div>
@if ($yearTotal > 0)
    <h2 style="margin-top: 28px">Importi in scadenza per mese, in euro</h2>
    <x-billing.columns :months="$calendar['months']->keys()->all()" :series="[['values' => $calendar['totals']->all()]]" action="showMonth" hint="Clicca per vedere le fatture" />
@endif
<h2 style="margin-top: 28px">Dettaglio {{ $selectedYear }}</h2>
<table class="stack">
    <thead>
        <tr><th>Mese</th><th>Fatture in scadenza</th><th class="num">Da incassare</th><th class="num">Totale progressivo</th></tr>
    </thead>
    <tbody>
        @foreach ($calendar['months'] as $month => $dues)
            @php
                $progressive += $calendar['totals'][$month];
                $lateCount = $dues->filter(fn ($due) => $due->due_on->lt(BillingClock::today()))->count();
            @endphp
            <tr>
                <td data-label="Mese" style="font-weight: 600">@if ($dues->isNotEmpty())<button type="button" class="link" wire:click="showMonth('{{ $month }}')">{{ Wording::month($month) }}</button>@else{{ Wording::month($month) }}@endif</td>
                <td data-label="Fatture">@if ($dues->isNotEmpty()){{ Wording::invoices($dues->count()) }}@if ($lateCount) <span class="negative">{{ $lateCount === 1 ? '1 scaduta' : "{$lateCount} scadute" }}</span>@endif @else<span class="muted">Nessuna</span>@endif</td>
                <td data-label="Da incassare" class="num" style="font-weight: 600">{{ $calendar['totals'][$month] ? Cents::format($calendar['totals'][$month]) : '' }}</td>
                <td data-label="Progressivo" class="num">{{ Cents::format($progressive) }}</td>
            </tr>
        @endforeach
        <tr style="font-weight: 600"><td data-label="Mese">Totale {{ $selectedYear }}</td><td data-label="Fatture">{{ $yearCount }}</td><td data-label="Da incassare" class="num">{{ Cents::format($yearTotal) }}</td><td></td></tr>
    </tbody>
</table>
<p class="muted">Conta le fatture non ancora incassate, nel mese in cui scadono. Gli importi sono quelli da incassare, IVA compresa dove dovuta.</p>

@if ($monthDues !== null)
    <x-billing.dialog close="showMonth(null)" wire:key="month-{{ $openMonth }}">
        <div class="inline between" style="align-items: flex-start; flex-wrap: nowrap">
            <div>
                <h2 style="margin: 0">Fatture in scadenza a {{ Wording::month($openMonth) }}</h2>
                <p class="muted" style="margin: 4px 0 0">{{ Wording::invoices($monthDues->count()) }} da incassare</p>
            </div>
            <button type="button" wire:click="showMonth(null)">Chiudi</button>
        </div>
        <p style="font-size: 26px; font-weight: 600; margin: 12px 0">{{ Cents::format(DuesTab::total($monthDues)) }}</p>
        <table class="stack">
            <thead>
                <tr><th>Fattura</th><th>Cliente</th><th>Scadenza</th><th>Situazione</th><th class="num">Importo</th></tr>
            </thead>
            <tbody>
                @foreach ($monthDues as $due)
                    @php
                        $term = Wording::termBetween($due->invoice->issued_on, $due->due_on);
                    @endphp
                    <tr>
                        <td data-label="Fattura">{{ $due->invoice->number }}<div class="muted">del {{ Wording::date($due->invoice->issued_on) }}</div></td>
                        <td data-label="Cliente">{{ $due->invoice->counterparty_name }}</td>
                        <td data-label="Scadenza">{{ Wording::date($due->due_on) }}@if (is_numeric($term))<div class="muted">a {{ $term }} giorni</div>@endif</td>
                        <td data-label="Situazione"><span @class(['negative' => Wording::daysTo($due->due_on) < 0])>{{ Wording::dueState($due->due_on) }}</span></td>
                        <td data-label="Importo" class="num">{{ Cents::format($due->netCents()) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </x-billing.dialog>
@endif
