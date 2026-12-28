@php
    use App\Domain\Billing\Cents;
@endphp
<div class="my-3">
    <div class="alert alert-info">
        È una stima sui soldi del conto, non sul bilancio. I soci possono prelevare solo utili di un bilancio approvato: fate confermare importi e modalità dal commercialista.
    </div>

    <form wire:submit="save" class="card border-0 shadow-sm mb-4"><div class="card-body">
        <h2 class="h5">Quanto volete prelevare</h2>
        <div class="row g-3">
            <x-billing.field name="owners_count" label="Soci" type="number" min="1" max="20" live class="col-6 col-lg-3" />
            <x-billing.field name="owners_net_yearly" label="Netto all'anno per socio (€)" type="number" step="0.01" min="0" live class="col-6 col-lg-3" />
            <x-billing.field name="monthly_income" label="Entrate al mese (€)" type="number" step="0.01" min="0" live class="col-6 col-lg-3" placeholder="{{ $averages->isEmpty() ? '' : 'Media: '.number_format($averages->averageIncome / 100, 0, ',', '.') }}" />
            <x-billing.field name="monthly_costs" label="Uscite al mese (€)" type="number" step="0.01" min="0" live class="col-6 col-lg-3" placeholder="{{ $averages->isEmpty() ? '' : 'Media: '.number_format($averages->averageCosts / 100, 0, ',', '.') }}" />
            <x-billing.field name="owners_vat_rate" label="IVA sulle fatture (%)" type="number" step="0.01" min="0" live class="col-6 col-lg-3" />
            <x-billing.field name="owners_tax_rate" label="IRES e IRAP (%)" type="number" step="0.01" min="0" live class="col-6 col-lg-3" />
            <x-billing.field name="owners_withholding_rate" label="Ritenuta sui dividendi (%)" type="number" step="0.01" min="0" live class="col-6 col-lg-3" />
            <x-billing.field name="owners_missing_reserve" label="Riserva legale da versare (€)" type="number" step="0.01" min="0" live class="col-6 col-lg-3" />
            <x-billing.field name="owners_minimum_cash" label="Da lasciare in cassa (€)" type="number" step="0.01" min="0" live class="col-6 col-lg-3" />
        </div>
        <p class="small text-body-secondary mt-3 mb-0">
            Entrate e uscite vuote: si usano le medie dei movimenti. IVA a 0 se i clienti sono in reverse charge.
            Le uscite possono contenere F24 con una parte di IRES e IRAP: in quel caso serve un po' meno.
        </p>
        @if ($canSave)
            <div class="text-end mt-3"><button type="submit" class="btn btn-outline-primary">Ricorda questi valori</button></div>
        @endif
    </div></form>

    @if (! $isValid)
        <div class="alert alert-warning">Correggi i campi segnati per vedere il risultato.</div>
    @elseif ($result === null)
        <div class="alert alert-info">Non ci sono movimenti bancari da cui ricavare le medie: scrivi tu entrate e uscite al mese.</div>
    @else
        @if (! $averages->isEmpty() && ! $averages->isReliable())
            <div class="alert alert-warning">Le medie si basano su {{ count($averages->months) === 1 ? 'un solo mese' : 'soli '.count($averages->months).' mesi' }}: con almeno sei il risultato è più affidabile.</div>
        @endif
        <div class="card border-0 shadow-sm mb-4"><div class="card-body">
            <h2 class="h5">Quanto deve entrare</h2>
            <div class="row g-3 mb-3">
                <div class="col-md-6"><div class="border rounded-3 p-3 h-100">
                    <div class="small text-body-secondary">Entrate necessarie al mese, IVA compresa</div>
                    <div class="fs-3 fw-bold">{{ Cents::format($result['needed']) }}</div>
                    <div>{{ $result['missing'] > 0 ? 'Mancano '.Cents::format($result['missing']).' al mese.' : 'Già coperto dalle entrate di adesso.' }}</div>
                </div></div>
                <div class="col-md-6"><div class="border rounded-3 p-3 h-100">
                    <div class="small text-body-secondary">Prelievo possibile con entrate e uscite di adesso</div>
                    <div class="fs-3 fw-bold">{{ Cents::format($result['possible']) }}</div>
                    <div>Netti all'anno per ogni socio.</div>
                </div></div>
            </div>
            <p>Ora entrano {{ Cents::format($result['income']) }} ed escono {{ Cents::format($result['costs']) }} al mese: {{ $result['surplus'] < 0 ? 'mancano' : 'avanzano' }} {{ Cents::format(abs($result['surplus'])) }}.</p>
            <h3 class="h6">Quanto deve avanzare in un anno</h3>
            <div class="overflow-auto">
                <table class="table table-sm mb-0">
                    <tbody>
                        @foreach ([
                            'net' => 'Netto ai soci',
                            'withholding' => 'Ritenuta sui dividendi',
                            'reserve' => 'Riserva legale, resta in azienda',
                            'taxes' => 'IRES e IRAP dell\'azienda',
                        ] as $key => $label)
                            <tr><td>{{ $label }}</td><td class="text-end">{{ Cents::format($result['yearly'][$key]) }}</td></tr>
                        @endforeach
                    </tbody>
                    <tfoot><tr class="fw-semibold"><td>Totale, tolta l'IVA</td><td class="text-end">{{ Cents::format($result['yearly']['required']) }}</td></tr></tfoot>
                </table>
            </div>
        </div></div>
    @endif

    @if ($cash !== null)
        <div class="card border-0 shadow-sm mb-4"><div class="card-body">
            <h2 class="h5">Quanto potete prelevare adesso</h2>
            @if ($cash['balance'] === null)
                <p class="text-body-secondary mb-0">Il saldo del conto non è noto: importa un estratto conto che lo contiene o scrivilo nelle impostazioni.</p>
            @else
                <p class="small text-body-secondary">
                    La riga «Adesso» non toglie stipendi e F24 ancora da pagare: guarda anche i mesi successivi, che seguono la <a href="{{ route('tesoreria.previsione') }}">previsione di cassa</a>.
                    Gli importi dei vari mesi non si sommano: quello che si preleva in un mese manca nei successivi.
                </p>
                <div class="overflow-auto">
                    <table class="table table-sm mb-0">
                        <thead><tr><th scope="col">Quando</th><th scope="col" class="text-end">In cassa</th><th scope="col" class="text-end">Oltre la cassa da lasciare</th><th scope="col" class="text-end">Netto per socio</th></tr></thead>
                        <tbody>
                            @foreach ($cash['rows'] as $row)
                                <tr class="{{ $loop->first ? 'fw-semibold' : '' }}">
                                    <td>{{ $row['label'] }}</td>
                                    <td class="text-end text-nowrap">{{ Cents::format($row['cents']) }}</td>
                                    <td class="text-end text-nowrap {{ $row['available'] < 0 ? 'text-danger' : '' }}">{{ $row['available'] < 0 ? 'Mancano '.Cents::format(-$row['available']) : Cents::format($row['available']) }}</td>
                                    <td class="text-end text-nowrap">{{ Cents::format($row['net']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div></div>
    @endif
</div>
