{{-- "Prelievo soci": due simulazioni, senza tasse di prelievo (solo IVA) e con le tasse attuali --}}
@php
    use App\Domain\Billing\Cents;
    use App\Support\Billing\Wording;
@endphp
@if ($averages->isEmpty())
    <p style="margin-top: 20px">Servono i movimenti della banca: carica un estratto conto da «Importa».</p>
@else
    @php
        $titles = ['Senza tasse di prelievo', 'Con le tasse attuali'];
        $scenarios = $goal['scenarios'];
        $monthsCount = count($averages->months);
        $grid = 'grid-template-columns: repeat(auto-fit, minmax(200px, 1fr))';
    @endphp
    <h2 style="margin: 22px 0 12px">Quanto deve entrare per il prelievo dei soci</h2>
    <div class="fields" style="{{ $grid }}; margin-bottom: 8px">
        <label>Soci<input inputmode="decimal" wire:model.live.debounce.400ms="owners.count"></label>
        <label>Prelievo all'anno per socio €<input inputmode="decimal" wire:model.live.debounce.400ms="owners.yearly"></label>
        <label>Entrate al mese €<input inputmode="decimal" wire:model.live.debounce.400ms="owners.income" placeholder="{{ number_format($averages->averageIncome / 100, 0, ',', '.') }}"><span class="muted" style="display: block">Vuoto: media dei movimenti</span></label>
        <label>Uscite al mese €<input inputmode="decimal" wire:model.live.debounce.400ms="owners.costs" placeholder="{{ number_format($averages->averageCosts / 100, 0, ',', '.') }}"><span class="muted" style="display: block">Vuoto: media, più l'IVA sulle entrate in più</span></label>
    </div>
    <details style="margin-bottom: 8px" wire:ignore.self>
        <summary><span>IVA, tasse e riserva</span></summary>
        <div class="fields" style="{{ $grid }}; padding-top: 6px">
            <label>IVA sulle fatture %<input inputmode="decimal" wire:model.live.debounce.400ms="owners.vat"><span class="muted" style="display: block">0 se i clienti sono in reverse charge</span></label>
            <label>Ritenuta sui dividendi %<input inputmode="decimal" wire:model.live.debounce.400ms="owners.withholding"></label>
            <label>IRES e IRAP %<input inputmode="decimal" wire:model.live.debounce.400ms="owners.taxes"><span class="muted" style="display: block">24% più 4,82% nel Lazio</span></label>
            <label>Riserva legale ancora da versare €<input inputmode="decimal" wire:model.live.debounce.400ms="owners.reserve"><span class="muted" style="display: block">0 se capitale e riserva arrivano già a 10.000 €</span></label>
        </div>
    </details>

    <div role="status" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 16px; margin: 16px 0 8px">
        @foreach ($scenarios as $index => $scenario)
            <div style="border: 1px solid var(--line); border-top: 6px solid var(--{{ $scenario['isCovered'] ? 'ok' : 'bad' }}); border-radius: 8px; padding: 16px 18px">
                <div style="font-weight: 600">{{ $titles[$index] }}</div>
                <div class="muted">{{ $index ? 'IVA, ritenuta, riserva, IRES e IRAP' : 'Solo IVA' }}</div>
                <div class="muted" style="margin-top: 12px">Devono entrare al mese</div>
                <div style="font-size: 30px; font-weight: 600; line-height: 1.2; font-variant-numeric: tabular-nums">{{ Cents::format($scenario['income']) }}</div>
                <p style="margin: 8px 0 12px">
                    @if ($scenario['isCovered'])
                        Coperto: potete incassare fino a {{ Cents::format(-$scenario['missing']) }} in meno al mese.
                    @else
                        Oggi mancano <b class="negative">{{ Cents::format($scenario['missing']) }}</b> al mese.
                    @endif
                </p>
                <div style="height: 12px; border-radius: 6px; background: var(--line); overflow: hidden" role="img" aria-label="Coperto al {{ round($scenario['coveredShare']) }}%"><div style="height: 100%; width: {{ round($scenario['coveredShare'], 2) }}%; background: var(--in)"></div></div>
            </div>
        @endforeach
    </div>
    <p class="muted" style="margin: 0 0 8px">Ora: entrate {{ Cents::format($goal['income']) }}, uscite {{ Cents::format($goal['costs']) }}, {{ $goal['surplus'] < 0 ? 'mancano' : 'avanzano' }} {{ Cents::format(abs($goal['surplus'])) }} al mese.</p>
    @if (! $averages->isReliable())
        <p class="warning">Le medie si basano su {{ $monthsCount === 1 ? 'un solo mese' : "soli {$monthsCount} mesi" }}. Carica almeno 6 mesi di estratti conto, oppure scrivi tu entrate e uscite.</p>
    @endif

    <div class="charts">
        <div class="span-2">
            <h2>Cosa serve per arrivarci</h2>
            <table>
                <thead><tr><th></th><th class="num" style="white-space: normal">Senza tasse</th><th class="num" style="white-space: normal">Con le tasse</th></tr></thead>
                <tbody>
                    <tr style="font-weight: 600"><td>Entrate necessarie al mese<div class="muted" style="font-weight: 400">IVA compresa</div></td>@foreach ($scenarios as $scenario)<td class="num">{{ Cents::format($scenario['income']) }}</td>@endforeach</tr>
                    <tr><td>Entrate necessarie all'anno<div class="muted">IVA compresa</div></td>@foreach ($scenarios as $scenario)<td class="num">{{ Cents::format($scenario['income'] * 12) }}</td>@endforeach</tr>
                    <tr><td>Oppure uscite al mese non oltre<div class="muted">Con le entrate di adesso</div></td>@foreach ($scenarios as $scenario)<td class="num">{{ $scenario['maximumCosts'] > 0 ? Cents::format($scenario['maximumCosts']) : 'Non basta' }}</td>@endforeach</tr>
                    <tr><td>Prelievo possibile in un anno<div class="muted">Per socio, con entrate e uscite di adesso</div></td>@foreach ($scenarios as $scenario)<td class="num">{{ Cents::format($scenario['possible']) }}</td>@endforeach</tr>
                </tbody>
            </table>
        </div>
        <div class="span-2">
            <h2>Quanto deve avanzare in un anno</h2>
            <table>
                <thead><tr><th>{{ $ownersCount === 1 ? 'Per 1 socio' : "Per {$ownersCount} soci" }}</th><th class="num" style="white-space: normal">Senza tasse</th><th class="num" style="white-space: normal">Con le tasse</th></tr></thead>
                <tbody>
                    @foreach (['net' => 'In tasca ai soci', 'withholding' => 'Ritenuta sui dividendi', 'reserve' => 'Riserva legale, resta in azienda', 'taxes' => "IRES e IRAP dell'azienda", 'required' => "Deve avanzare, tolta l'IVA"] as $part => $label)
                        <tr @if ($part === 'required') style="font-weight: 600" @endif><td>{{ $label }}</td>@foreach ($scenarios as $scenario)<td class="num">{{ Cents::format($scenario[$part]) }}</td>@endforeach</tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="span-2">
            <h2>Mese per mese</h2>
            <table class="stack">
                <thead>
                    <tr><th>Mese</th><th class="num">Entrate</th><th class="num">Uscite</th><th class="num">Avanzo</th><th class="num">Senza tasse</th><th class="num">Con le tasse</th></tr>
                </thead>
                <tbody>
                    @foreach ($averages->months as $month => $flows)
                        @php
                            $surplus = $flows['income'] - $flows['costs'];
                        @endphp
                        <tr>
                            <td data-label="Mese">{{ Wording::month($month) }}</td>
                            <td data-label="Entrate" class="num">{{ Cents::format($flows['income']) }}</td>
                            <td data-label="Uscite" class="num">{{ Cents::format($flows['costs']) }}</td>
                            <td data-label="Avanzo" @class(['num', 'negative' => $surplus < 0])>{{ Cents::format($surplus) }}</td>
                            @foreach ($scenarios as $index => $scenario)
                                <td data-label="{{ $index ? 'Con tasse' : 'Senza tasse' }}" @class(['num', 'negative' => $surplus < $scenario['monthly']])>{{ $surplus >= $scenario['monthly'] ? 'Raggiunto' : 'Sotto di '.Cents::format($scenario['monthly'] - $surplus) }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    <h2 style="margin: 40px 0 12px">Quanto potete prelevare adesso</h2>
    <label style="max-width: 320px; font-size: 16px; font-weight: 600; color: var(--ink)">Quanto volete lasciare in cassa €<input inputmode="decimal" wire:model.live.debounce.400ms="owners.cash" style="font-size: 22px; font-weight: 600; border: 2px solid var(--blue)"></label>
    <p class="muted" style="margin: 6px 0 16px">Scrivi la cifra che vuoi: i conti qui sotto cambiano subito.</p>
    <p role="note" style="border: 1px solid var(--line); border-left: 6px solid var(--warning); border-radius: 8px; padding: 12px 16px; margin: 0 0 16px; max-width: 820px"><b>Attenzione:</b> questi conti tolgono i bonifici in attesa, ma <b>non gli stipendi e gli F24 che devono ancora uscire</b>. Prima di prelevare, lasciate in cassa almeno quanto serve a pagarli.</p>
    @if ($cash === null)
        <p>Scrivi la giacenza in «Entrate e uscite» o carica un estratto conto.</p>
    @else
        <p style="margin: 0 0 12px">Adesso: {{ Cents::format($cash['balance']['cents']) }} sul conto al {{ Wording::date($cash['balance']['on']) }}{{ $cash['pending'] ? ', meno '.Cents::format($cash['pending']).' di bonifici in attesa' : '' }}.
            {{ $cash['extra'] > 0 ? 'Oltre ai '.Cents::format($cash['minimum']).' da lasciare ci sono '.Cents::format($cash['extra']).'.' : 'Mancano '.Cents::format(-$cash['extra']).' per arrivare ai '.Cents::format($cash['minimum']).' da lasciare.' }}</p>
        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 16px; margin-bottom: 18px">
            @foreach ($cash['perOwner'] as $index => $amount)
                <div style="background: var(--panel); border-radius: 8px; padding: 16px 18px">
                    <div style="font-weight: 600">{{ $titles[$index] }}</div>
                    <div class="muted">{{ $index ? 'Tolte ritenuta, riserva, IRES e IRAP' : "Tutto quello che c'è in più" }}</div>
                    <div @class(['negative' => $cash['extra'] <= 0]) style="font-size: 30px; font-weight: 600; line-height: 1.3; font-variant-numeric: tabular-nums">{{ Cents::format($amount) }}</div>
                    <div class="muted">A testa, netti. In tutto {{ Cents::format($amount * $ownersCount) }}</div>
                </div>
            @endforeach
        </div>
        <table class="stack">
            <thead>
                <tr><th>Mese</th><th class="num">In cassa</th><th class="num">Prelevabile dal conto</th><th class="num">A testa senza tasse</th><th class="num">A testa con le tasse</th></tr>
            </thead>
            <tbody>
                @foreach ($cash['rows'] as $row)
                    <tr @if ($row['kind'] !== 'past') style="{{ $row['kind'] === 'now' ? 'font-weight: 600' : 'color: var(--muted)' }}" @endif>
                        <td data-label="Mese">{{ Wording::month($row['month']) }}<div class="muted" style="font-weight: 400">{{ match ($row['kind']) { 'past' => 'Saldo di fine mese', 'forecast' => 'Previsione', default => 'Saldo al '.Wording::date($cash['balance']['on']).($cash['pending'] ? ', meno i bonifici in attesa' : '') } }}</div></td>
                        <td data-label="In cassa" class="num">{{ Cents::format($row['cents']) }}</td>
                        <td data-label="Prelevabile" class="num">@if ($row['extra'] > 0){{ Cents::format($row['extra']) }}@else<span class="negative">Mancano {{ Cents::format(-$row['extra']) }}</span>@endif</td>
                        <td data-label="Senza tasse" class="num">{{ Cents::format($row['perOwner'][0]) }}</td>
                        <td data-label="Con le tasse" class="num">{{ Cents::format($row['perOwner'][1]) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <p class="muted">Si aggiorna quando carichi un nuovo estratto conto. Le previsioni usano l'andamento medio del conto: {{ $cash['trend'] < 0 ? 'scende' : 'sale' }} di {{ Cents::format(abs($cash['trend'])) }} al mese. Gli importi dei vari mesi non si sommano: se prelevate in un mese, dopo ce n'è di meno.</p>
    @endif
    <p class="muted" style="margin-top: 20px">È una stima sui soldi del conto, non sul bilancio. «Senza tasse» è solo un confronto: sugli utili prelevati le tasse si pagano. I soci possono prelevare solo utili risultanti dal bilancio approvato. Gli F24 nelle uscite possono contenere già una parte di IRES e IRAP: in quel caso ne serve un po' meno. Fai confermare importi e modalità dal commercialista.</p>
@endif
