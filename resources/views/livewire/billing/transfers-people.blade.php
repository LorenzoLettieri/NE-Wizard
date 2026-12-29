{{-- "Fatti, per beneficiario" e "Ricevuti, per cliente" --}}
@php
    use App\Domain\Billing\Cents;
    use App\Domain\Treasury\PartyMovement;
    use App\Support\Billing\Wording;
@endphp
<div x-data="{ search: '' }" wire:key="transfers-{{ $view }}">
    @if ($report->parties === [])
        <p>Nessun bonifico.</p>
    @else
        <h2 style="margin: 0">{{ $isReceived ? 'Bonifici ricevuti dai clienti' : 'Bonifici fatti' }} dal {{ Wording::date($from) }} al {{ Wording::date($to) }}</h2>
        <p class="muted" style="margin: 4px 0 12px">Clicca su un nome per vedere tutti i suoi bonifici.</p>
        <label style="max-width: 420px; margin-bottom: 12px">Cerca un nome<input type="search" x-model="search"></label>
        <table class="stack">
            <thead>
                <tr><th>{{ $isReceived ? 'Cliente' : 'Beneficiario' }}</th><th class="num">Bonifici</th><th>Ultimo</th>@if ($report->pending)<th class="num">In attesa</th>@endif<th class="num">Totale</th></tr>
            </thead>
            <tbody>
                @foreach ($report->parties as $party)
                    <tr data-search="{{ mb_strtolower($party['name']) }}" x-show="$el.dataset.search.includes(search.toLowerCase())">
                        <td data-label="Nome"><button type="button" class="link" wire:click="openPerson(@js($party['name']))">{{ $party['name'] }}</button></td>
                        <td data-label="Bonifici" class="num">{{ $party['count'] }}</td>
                        <td data-label="Ultimo">{{ Wording::date($party['lastOn']) }}</td>
                        @if ($report->pending)<td data-label="In attesa" class="num warning">{{ $party['pending'] ? Cents::format($party['pending']) : '' }}</td>@endif
                        <td data-label="Totale" class="num" style="font-weight: 600">{{ Cents::format($party['total']) }}</td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr style="font-weight: 600"><td data-label="Nome">Totale</td><td data-label="Bonifici" class="num">{{ $report->count }}</td><td></td>@if ($report->pending)<td data-label="In attesa" class="num">{{ Cents::format($report->pending) }}</td>@endif<td data-label="Totale" class="num">{{ Cents::format($report->total) }}</td></tr>
            </tfoot>
        </table>
    @endif

    @if ($personMovements)
        @php
            $settled = array_filter($personMovements, fn (PartyMovement $movement) => ! $movement->isPending);
            $pendingCount = count($personMovements) - count($settled);
            $total = array_sum(array_map(fn (PartyMovement $movement) => $movement->cents, $settled));
        @endphp
        <x-billing.dialog close="openPerson(null)" wire:key="person">
            <div class="inline between" style="align-items: flex-start">
                <div>
                    <h2 style="margin: 0">{{ $openName }}</h2>
                    <p class="muted" style="margin: 4px 0 0">{{ $isReceived ? 'Bonifici ricevuti' : 'Bonifici a suo favore' }}: {{ count($settled) }}{{ $pendingCount ? ", in attesa: {$pendingCount}" : '' }}</p>
                </div>
                <div class="inline">
                    <button type="button" class="primary" x-on:click="window.billingPrint('sheet-person')">Stampa</button>
                    <button type="button" wire:click="openPerson(null)">Chiudi</button>
                </div>
            </div>
            <table class="stack" style="margin-top: 14px">
                <thead>
                    <tr><th>Data</th><th>Causale</th>@if ($receipts->isNotEmpty())<th>Ricevuta</th>@endif<th class="num">Importo</th></tr>
                </thead>
                <tbody>
                    @foreach ($personMovements as $movement)
                        <tr>
                            <td data-label="Data">{{ Wording::date($movement->on) }}</td>
                            <td data-label="Causale" style="overflow-wrap: anywhere">
                                {{ $movement->description }}
                                @if ($movement->isPending)<div class="warning" style="margin: 0">In attesa, non compreso nella somma</div>@endif
                                @if ($movement->isUnverified)<div class="muted">Dalla ricevuta, non verificato in banca</div>@endif
                            </td>
                            @if ($receipts->isNotEmpty())<td data-label="Ricevuta">@if ($receipt = $receipts->get($movement->transferId))<a class="button" href="{{ route('media.download', $receipt) }}">PDF</a>@endif</td>@endif
                            <td data-label="Importo" class="num">{{ Cents::format($movement->cents) }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr style="font-weight: 600; font-size: 18px"><td>Somma</td><td></td>@if ($receipts->isNotEmpty())<td></td>@endif<td data-label="Importo" class="num">{{ Cents::format($total) }}</td></tr>
                </tfoot>
            </table>
            <x-billing.sheet id="sheet-person" :title="($isReceived ? 'Bonifici ricevuti da ' : 'Bonifici a favore di ').$openName">
                <table>
                    <thead><tr><th>Data</th><th>Causale</th><th class="num">Importo</th></tr></thead>
                    <tbody>
                        @foreach ($personMovements as $movement)
                            <tr><td>{{ Wording::date($movement->on) }}</td><td class="text">{{ $movement->description }}{{ $movement->isPending ? ' (in attesa, non compreso nella somma)' : '' }}</td><td class="num">{{ Cents::amount($movement->cents) }}</td></tr>
                        @endforeach
                    </tbody>
                    <tfoot><tr><td>Somma</td><td>Bonifici: {{ count($settled) }}</td><td class="num">{{ Cents::amount($total) }}</td></tr></tfoot>
                </table>
            </x-billing.sheet>
        </x-billing.dialog>
    @endif
</div>
