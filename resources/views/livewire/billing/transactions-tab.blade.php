@php
    use App\Domain\Billing\Cents;
    use App\Domain\Treasury\InvoiceCitation;
    use App\Services\Treasury\TransactionMatching;
    use App\Support\Billing\Wording;
@endphp
<div>
    <x-billing.notice :text="$notice" :is-error="$noticeIsError" />

    @if ($from === null)
        <p>Nessun movimento. Carica un estratto conto da «Importa».</p>
    @else
        <label style="max-width: 420px; margin-bottom: 12px">Cerca nella descrizione<input type="search" wire:model.live.debounce.300ms="search"></label>
        <p style="font-weight: 600; margin-bottom: 4px">Dal {{ Wording::date($from) }} al {{ Wording::date($to) }}: dare {{ Cents::format($outgoingCents) }}, avere {{ Cents::format($incomingCents) }}</p>
        @if ($balance)
            <p style="margin-top: 0">Saldo calcolato al {{ Wording::date($balance['on']) }}: <b>{{ Cents::format($balance['cents']) }}</b> <span class="muted">Saldo della banca al {{ Wording::date($balance['from']) }} più i movimenti successivi.</span></p>
        @endif
        <table class="stack transactions" x-data="billingLinks(@js($choices))">
            <thead>
                <tr><th>Data</th><th>Descrizione</th><th>Collegato a</th><th class="num">Dare (uscite)</th><th class="num">Avere (entrate)</th></tr>
            </thead>
            <tbody>
                @forelse ($transactions as $transaction)
                    @php
                        [$link, $text] = TransactionMatching::currentLink($transaction);
                        $cents = $transaction->cents();
                        $cited = $cents > 0 && $link === '' ? InvoiceCitation::numbersIn($transaction->description) : [];
                    @endphp
                    <tr wire:key="transaction-{{ $transaction->id }}-{{ $link }}">
                        <td data-label="Data">{{ Wording::date($transaction->booked_on) }}</td>
                        <td data-label="Descrizione" style="overflow-wrap: anywhere">
                            {{ $transaction->description }}
                            @if ($transaction->is_internal_transfer)<div class="muted">Giro sul tuo stesso conto, escluso dalle analisi</div>@endif
                            @if ($cited)<div class="muted">Cita: {{ implode(', ', array_map(fn (int $number) => "{$number}/A", $cited)) }}</div>@endif
                        </td>
                        <td data-label="Collegato a"><x-billing.link-select :$link :$text :incoming="$cents > 0" :disabled="! $canEdit" :action="'$wire.setLink('.$transaction->id.', $event.target.value)'" /></td>
                        <td data-label="Dare" class="num">{{ $cents < 0 ? Cents::format(-$cents) : '' }}</td>
                        <td data-label="Avere" class="num">{{ $cents > 0 ? Cents::format($cents) : '' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5">Nessun movimento trovato.</td></tr>
                @endforelse
                @if ($count > $transactions->count())
                    <tr wire:key="more"><td colspan="5">Mostrati {{ $transactions->count() }} movimenti su {{ $count }}. <button type="button" wire:click="showMore">Mostra altri 200</button></td></tr>
                @endif
            </tbody>
        </table>
    @endif

    @assets
        @include('billing.link-choices')
    @endassets
</div>
