@php
    use App\Domain\Billing\Cents;
    use App\Domain\Billing\LateCost;
    use App\Models\Invoice;
    use App\Support\Billing\Wording;

    $invoice = $due->invoice;
    $isCollected = $due->isCollected();
    $days = $due->due_on ? Wording::daysTo($due->due_on) : null;
    $term = Wording::termBetween($invoice->issued_on, $due->due_on);
@endphp
<tr wire:key="due-{{ $due->id }}">
    <td data-label="Fattura">{{ $invoice->number }}<div class="muted">del {{ Wording::date($invoice->issued_on) }}</div></td>
    <td data-label="Cliente">{{ $invoice->counterparty_name }}</td>
    <td data-label="Scadenza">
        @if ($due->due_on)
            <b style="font-weight: 600">{{ Wording::month($due->due_on) }}</b>
            <div class="muted">{{ Wording::date($due->due_on) }}{{ is_numeric($term) ? ", a {$term} giorni" : '' }}</div>
        @else
            Da indicare
        @endif
    </td>
    {{-- Le celle senza contenuto restano senza spazi: sul telefono si nascondono --}}
    <td data-label="Mancano" style="font-weight: 600">@if ($isCollected)<span class="muted">Incassata</span>@elseif ($days === null)<span class="warning">Senza scadenza</span>@elseif ($days === 0)<span class="warning">Scade oggi</span>@elseif ($days > 0)<span @class(['warning' => $days <= 30])>{{ Wording::days($days) }}</span>@endif</td>
    <td data-label="Scaduta da" style="font-weight: 600">@if (! $isCollected && $days < 0)<span class="negative">{{ Wording::days(-$days) }}</span><div class="muted" style="font-weight: 400">Persi {{ Cents::format(LateCost::share($due->netCents(), $inflationPoints, -$days)) }}</div>@endif</td>
    <td data-label="Importo" class="num">{{ Cents::format($due->netCents()) }}</td>
    <td data-label="Previsto">@unless ($isCollected)<input type="date" value="{{ ($due->expected_on ?? $due->due_on)?->toDateString() }}" aria-label="Incasso previsto {{ $invoice->number }}" x-on:change="$wire.setExpectedOn({{ $due->id }}, $event.target.value)" @disabled(! $canEdit)>@endunless</td>
    <td data-label="Incassata"><input type="checkbox" wire:key="collected-{{ $due->id }}-{{ (int) $isCollected }}" @checked($isCollected) aria-label="Incassata {{ $invoice->number }}" x-on:change="$wire.setCollected({{ $due->id }}, $event.target.checked)" @disabled(! $canEdit)></td>
    <td data-label="Azioni">
        @if ($canEdit)
            <div class="inline">
                <button type="button" wire:click="edit({{ $due->id }})">Modifica</button>
                @if ($invoice->source === Invoice::SOURCE_SCHEDULE && $canDelete)
                    <button type="button" class="danger" wire:click="askDelete({{ $due->id }})">Elimina</button>
                @endif
            </div>
        @endif
    </td>
</tr>
