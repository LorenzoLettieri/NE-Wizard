@php
    use App\Domain\Billing\Cents;
@endphp
<div class="my-3">
    <div class="text-end mb-2"><x-billing.print-button /></div>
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
            Entrate e uscite vuote: si usano le medie dei movimenti, più l'IVA sulle entrate che aggiungi. «Senza tasse» è solo un confronto: sugli utili prelevati le tasse si pagano. IVA a 0 se i clienti sono in reverse charge.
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
            <p>Ora entrano {{ Cents::format($result['income']) }} ed escono {{ Cents::format($result['costs']) }} al mese: {{ $result['surplus'] < 0 ? 'mancano' : 'avanzano' }} {{ Cents::format(abs($result['surplus'])) }}.</p>
            <div class="row g-3 mb-4">
                @foreach ($result['scenarios'] as $name => $scenario)
                    <div class="col-md-6"><div class="border rounded-3 p-3 h-100">
                        <div class="fw-semibold">{{ $name }}</div>
                        <div class="small text-body-secondary">{{ $loop->first ? 'Solo IVA: serve da confronto' : 'IVA, ritenuta, riserva, IRES e IRAP' }}</div>
                        <div class="small text-body-secondary mt-2">Devono entrare al mese, IVA compresa</div>
                        <div class="fs-3 fw-bold">{{ Cents::format($scenario['needed']) }}</div>
                        <div class="{{ $scenario['missing'] > 0 ? 'text-danger' : '' }}">{{ $scenario['missing'] > 0 ? 'Mancano '.Cents::format($scenario['missing']).' al mese.' : 'Già coperto dalle entrate di adesso.' }}</div>
                        <div class="progress mt-2" role="progressbar" aria-label="{{ $name }}: avanzo coperto" aria-valuenow="{{ $scenario['covered'] }}" aria-valuemin="0" aria-valuemax="100"><div class="progress-bar" style="width: {{ $scenario['covered'] }}%"></div></div>
                        <div class="small text-body-secondary mt-1">L'avanzo di adesso copre il {{ $scenario['covered'] }}% di quello che serve.</div>
                    </div></div>
                @endforeach
            </div>

            @php
                $scenarios = array_values($result['scenarios']);
                $rows = [
                    'Cosa serve per arrivarci' => [
                        ['Entrate necessarie al mese, IVA compresa', fn ($scenario) => Cents::format($scenario['needed'])],
                        ['Entrate necessarie all\'anno, IVA compresa', fn ($scenario) => Cents::format($scenario['needed'] * 12)],
                        ['Oppure uscite al mese non oltre', fn ($scenario) => $scenario['maximumCosts'] > 0 ? Cents::format($scenario['maximumCosts']) : 'Non basta'],
                        ['Prelievo possibile in un anno, per socio', fn ($scenario) => Cents::format($scenario['possible'])],
                    ],
                    'Quanto deve avanzare in un anno' => [
                        ['Netto ai soci', fn ($scenario) => Cents::format($scenario['yearly']['net'])],
                        ['Ritenuta sui dividendi', fn ($scenario) => Cents::format($scenario['yearly']['withholding'])],
                        ['Riserva legale, resta in azienda', fn ($scenario) => Cents::format($scenario['yearly']['reserve'])],
                        ['IRES e IRAP dell\'azienda', fn ($scenario) => Cents::format($scenario['yearly']['taxes'])],
                        ['Totale, tolta l\'IVA', fn ($scenario) => Cents::format($scenario['yearly']['required'])],
                    ],
                ];
            @endphp
            @foreach ($rows as $title => $lines)
                <h3 class="h6">{{ $title }}</h3>
                <div class="overflow-auto mb-4">
                    <table class="table table-sm mb-0">
                        <thead><tr><th></th><th scope="col" class="text-end">Senza tasse</th><th scope="col" class="text-end">Con le tasse</th></tr></thead>
                        <tbody>
                            @foreach ($lines as [$label, $value])
                                <tr class="{{ $loop->last && $loop->parent->last ? 'fw-semibold' : '' }}"><td>{{ $label }}</td>@foreach ($scenarios as $scenario)<td class="text-end text-nowrap">{{ $value($scenario) }}</td>@endforeach</tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endforeach

            @unless ($averages->isEmpty())
                <h3 class="h6">Mese per mese: l'avanzo è bastato?</h3>
                <div class="overflow-auto">
                    <table class="table table-sm mb-0">
                        <thead><tr><th scope="col">Mese</th><th scope="col" class="text-end">Entrate</th><th scope="col" class="text-end">Uscite</th><th scope="col" class="text-end">Avanzo</th><th scope="col" class="text-end">Senza tasse</th><th scope="col" class="text-end">Con le tasse</th></tr></thead>
                        <tbody>
                            @foreach ($averages->months as $month => $row)
                                <tr>
                                    <td class="text-nowrap">{{ \Illuminate\Support\Str::ucfirst(\Carbon\CarbonImmutable::parse($month.'-01')->locale('it')->translatedFormat('F Y')) }}</td>
                                    <td class="text-end text-nowrap">{{ Cents::format($row['income']) }}</td>
                                    <td class="text-end text-nowrap">{{ Cents::format($row['costs']) }}</td>
                                    <td class="text-end text-nowrap {{ $row['income'] < $row['costs'] ? 'text-danger' : '' }}">{{ Cents::format($row['income'] - $row['costs']) }}</td>
                                    @foreach ($scenarios as $scenario)
                                        <td class="text-end text-nowrap">{{ $scenario['months'][$month] <= 0 ? 'Raggiunto' : 'Sotto di '.Cents::format($scenario['months'][$month]) }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endunless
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
                        <thead><tr><th scope="col">Quando</th><th scope="col" class="text-end">In cassa</th><th scope="col" class="text-end">Oltre la cassa da lasciare</th><th scope="col" class="text-end">Per socio senza tasse</th><th scope="col" class="text-end">Netto per socio</th></tr></thead>
                        <tbody>
                            @foreach ($cash['rows'] as $row)
                                <tr class="{{ ['now' => 'fw-semibold', 'forecast' => 'text-body-secondary'][$row['kind']] ?? '' }}">
                                    <td>{{ $row['label'] }}</td>
                                    <td class="text-end text-nowrap">{{ Cents::format($row['cents']) }}</td>
                                    <td class="text-end text-nowrap {{ $row['available'] < 0 ? 'text-danger' : '' }}">{{ $row['available'] < 0 ? 'Mancano '.Cents::format(-$row['available']) : Cents::format($row['available']) }}</td>
                                    <td class="text-end text-nowrap">{{ Cents::format($row['untaxed']) }}</td>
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
