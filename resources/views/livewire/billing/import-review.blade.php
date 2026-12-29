{{-- Controllo dei movimenti letti prima di importarli --}}
@php
    use App\Domain\Billing\Cents;
    use App\Support\Billing\Wording;
    use Carbon\CarbonImmutable;
@endphp
<div wire:key="review" x-data="billingLinks(@js($reviewed['choices']))">
    <h2>Controlla {{ $reviewed['fileName'] }}</h2>
    <p class="{{ $reviewed['check'][1] }}" role="status" style="font-weight: 600; white-space: pre-line">{{ $reviewed['check'][0] }}</p>
    @if ($reviewed['signsUnknown'])
        <p class="warning">Alcuni importi nel file non hanno il segno: verifica la colonna Dare/Avere.</p>
    @endif
    @if ($reviewed['partialMonths'])
        <p class="warning">Per {{ implode(', ', $reviewed['partialMonths']) }} il PDF contiene solo i singoli bonifici, non l'estratto conto: stipendi, F24 e altre spese mancano finché non esce l'estratto conto o non carichi il CSV.</p>
    @endif
    @if ($reviewed['newContacts'])
        <label class="inline" style="margin-bottom: 10px"><input type="checkbox" wire:model="addContacts"> <span>Aggiungi in rubrica i contatti nuovi: {{ $reviewed['newContacts'] }}</span></label>
    @endif
    @if ($reviewed['closingCents'] !== null)
        <label class="inline" style="margin-bottom: 10px"><input type="checkbox" wire:model="updateBalance"> <span>Aggiorna la giacenza a {{ Cents::format($reviewed['closingCents']) }}, saldo al {{ $reviewed['closingOn'] }}</span></label>
    @else
        <label style="max-width: 420px; margin-bottom: 12px">Saldo del conto al {{ $reviewed['closingOn'] }} (il file non lo contiene)<input inputmode="decimal" placeholder="Facoltativo" wire:model="typedBalance"></label>
    @endif
    <div class="inline" style="margin-bottom: 12px">
        <button type="button" class="primary" wire:click="saveReview" wire:loading.attr="disabled">Importa i movimenti</button>
        <button type="button" wire:click="cancelReview">Annulla</button>
    </div>
    <table class="stack review">
        <thead>
            <tr><th>Importa</th><th>Data</th><th>Descrizione</th><th>Dare/Avere</th><th class="num">Importo</th><th>Collega a</th></tr>
        </thead>
        <tbody>
            @foreach ($reviewed['lines'] as $index => $line)
                @php
                    $isFlipped = in_array($index, $flipped, true);
                    $isIncoming = $line['cents'] > 0 !== $isFlipped;
                    $link = $links[$index] ?? '';
                @endphp
                <tr wire:key="line-{{ $index }}-{{ (int) $isIncoming }}-{{ $link }}">
                    <td data-label="Importa">@if ($line['isDuplicate'])<span class="muted">Già presente</span>@else<input type="checkbox" @checked(! in_array($index, $skipped, true)) x-on:change="$wire.setIncluded({{ $index }}, $event.target.checked)" aria-label="Importa riga {{ $index + 1 }}">@endif</td>
                    <td data-label="Data">{{ Wording::date(CarbonImmutable::parse($line['bookedOn'])) }}</td>
                    <td data-label="Descrizione">{{ $line['description'] }}</td>
                    <td data-label="Dare/Avere">
                        @if ($line['isDuplicate'])
                            {{ $isIncoming ? 'Avere' : 'Dare' }}
                        @else
                            <select aria-label="Dare o avere" x-on:change="$wire.flip({{ $index }}, $event.target.value !== '{{ $line['cents'] > 0 ? 'in' : 'out' }}')">
                                <option value="out" @selected(! $isIncoming)>Dare</option>
                                <option value="in" @selected($isIncoming)>Avere</option>
                            </select>
                        @endif
                    </td>
                    <td data-label="Importo" class="num">{{ Cents::format(abs($line['cents'])) }}</td>
                    <td data-label="Collega a">@unless ($line['isDuplicate'])<x-billing.link-select label="Collega a" :$link :text="$reviewed['linkTexts'][$link] ?? ''" :incoming="$isIncoming" :action="'$wire.setLink('.$index.', $event.target.value)'" />@endunless</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    @if ($reviewed['count'] > count($reviewed['lines']))
        <p>Mostrati {{ count($reviewed['lines']) }} movimenti su {{ $reviewed['count'] }}: vengono importati tutti. <button type="button" wire:click="showMore">Mostra altri 200</button></p>
    @endif
</div>
