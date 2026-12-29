@php
    use App\Domain\Billing\Cents;
    use App\Support\Billing\Wording;

    $monthName = Wording::month($chosen);
    $monthEnd = Wording::date($chosen->endOfMonth());
@endphp
<div>
    <x-billing.notice :text="$notice" :is-error="$noticeIsError" />

    <div class="fields" style="margin: 0">
        <label>Giacenza del conto €<input inputmode="decimal" wire:model.live.debounce.500ms="balance" @disabled(! $canEdit)></label>
        @if ($bankBalance)
            <div class="muted" style="grid-column: 1 / -1; order: 9">Dai movimenti della banca il saldo al {{ Wording::date($bankBalance['on']) }} è {{ Cents::format($bankBalance['cents']) }}. @if ($canEdit)<button type="button" wire:click="useBankBalance">Usa questo</button>@endif</div>
        @endif
        <x-billing.month-select :options="$monthOptions" />
        @if ($canEdit)
            <div class="span-2" style="align-self: end"><button type="button" wire:click="openExpenses">Spese presunte{{ $plannedCount ? " ({$plannedCount})" : '' }}</button></div>
        @endif
    </div>

    <div class="tiles">
        <div><span class="muted">{{ $isCurrentMonth ? 'Giacenza oggi' : 'Saldo previsto a inizio mese' }}</span><b @class(['negative' => $forecast->openingCents < 0])>{{ Cents::format($forecast->openingCents) }}</b></div>
        <div><span class="muted">Uscite previste</span><b>{{ Cents::format(-$forecast->expenseCents) }}</b></div>
        <div><span class="muted">Fatture da incassare</span><b>{{ Cents::format($forecast->incomeCents) }}</b></div>
        <div class="main"><span class="muted">Saldo previsto al {{ $monthEnd }}</span><b>{{ Cents::format($forecast->closingCents) }}</b></div>
    </div>
    @foreach ($warnings as $warning)
        <p class="warning">{{ $warning }}</p>
    @endforeach

    <div class="inline between" style="margin-top: 30px">
        <h2 style="margin: 0">Movimenti previsti di {{ $monthName }}</h2>
        <button type="button" class="primary" x-data x-on:click="window.billingPrint('sheet-forecast')">Stampa</button>
    </div>
    @if ($forecast->rows === [])
        <p>Nessun movimento previsto.</p>
    @else
        <table class="stack">
            <thead>
                <tr><th>Data</th><th>Voce</th><th class="num">Dare (uscite)</th><th class="num">Avere (entrate)</th><th class="num">Saldo</th></tr>
            </thead>
            <tbody>
                @foreach ($forecast->rows as $row)
                    <tr>
                        <td data-label="Data">{{ Wording::date($row['entry']->on) }}</td>
                        <td data-label="Voce">{{ $row['entry']->label }}</td>
                        <td data-label="Dare" class="num">{{ $row['entry']->cents < 0 ? Cents::format(-$row['entry']->cents) : '' }}</td>
                        <td data-label="Avere" class="num">{{ $row['entry']->cents > 0 ? Cents::format($row['entry']->cents) : '' }}</td>
                        <td data-label="Saldo" @class(['num', 'negative' => $row['balance'] < 0])>{{ Cents::format($row['balance']) }}</td>
                    </tr>
                @endforeach
                <tr style="font-weight: 600">
                    <td></td>
                    <td data-label="Voce">Totali e saldo previsto</td>
                    <td data-label="Dare" class="num">{{ Cents::format($forecast->expenseCents) }}</td>
                    <td data-label="Avere" class="num">{{ Cents::format($forecast->incomeCents) }}</td>
                    <td data-label="Saldo" @class(['num', 'negative' => $forecast->closingCents < 0])>{{ Cents::format($forecast->closingCents) }}</td>
                </tr>
            </tbody>
        </table>
    @endif

    <x-billing.sheet id="sheet-forecast" :title="'Movimenti previsti di '.$monthName">
        <table>
            <thead>
                <tr><th>Data</th><th>Descrizione</th><th class="num">Dare</th><th class="num">Avere</th><th class="num">Saldo</th></tr>
            </thead>
            <tbody>
                <tr><td></td><td>{{ $isCurrentMonth ? 'Giacenza del conto'.($balanceOn ? ' al '.Wording::date($balanceOn) : '') : 'Saldo previsto a inizio mese' }}</td><td></td><td></td><td class="num">{{ Cents::amount($forecast->openingCents) }}</td></tr>
                @foreach ($forecast->rows as $row)
                    <tr>
                        <td>{{ Wording::date($row['entry']->on) }}</td>
                        <td class="text">{{ $row['entry']->label }}</td>
                        <td class="num">{{ $row['entry']->cents < 0 ? Cents::amount(-$row['entry']->cents) : '' }}</td>
                        <td class="num">{{ $row['entry']->cents > 0 ? Cents::amount($row['entry']->cents) : '' }}</td>
                        <td class="num">{{ Cents::amount($row['balance']) }}</td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr><td></td><td>Totali e saldo previsto al {{ $monthEnd }}</td><td class="num">{{ Cents::amount($forecast->expenseCents) }}</td><td class="num">{{ Cents::amount($forecast->incomeCents) }}</td><td class="num">{{ Cents::amount($forecast->closingCents) }}</td></tr>
            </tfoot>
        </table>
    </x-billing.sheet>

    @if ($expenses !== null)
        <x-billing.dialog close="closeExpenses()" wire:key="planned-expenses">
            <h2>Spese presunte {{ $isCurrentMonth ? 'da qui al' : 'fino al' }} {{ $monthEnd }}</h2>
            <datalist id="expense-payees">
                @foreach ($payees as $payee)
                    <option value="{{ $payee }}"></option>
                @endforeach
            </datalist>
            <form wire:submit="saveExpenses">
                @foreach ($expenses as $index => $expense)
                    <div class="planned" wire:key="expense-{{ $expense['key'] }}">
                        <label>Conta<input type="checkbox" wire:model.live="expenses.{{ $index }}.is_counted"></label>
                        <label>Descrizione o beneficiario<input wire:model.live.debounce.400ms="expenses.{{ $index }}.description" list="expense-payees" maxlength="80" autocomplete="off" @if ($expense['key'] === $focusKey) x-init="$nextTick(() => $el.focus())" @endif></label>
                        <label>Importo €<input inputmode="decimal" wire:model.live.debounce.400ms="expenses.{{ $index }}.amount"></label>
                        <label>Data<input type="date" max="{{ $chosen->endOfMonth()->toDateString() }}" wire:model="expenses.{{ $index }}.planned_on"></label>
                        <button type="button" wire:click="removeExpense({{ $index }})" aria-label="Elimina riga {{ $index + 1 }}">✕</button>
                    </div>
                @endforeach
                <button type="button" wire:click="addExpense">Aggiungi riga</button>
                <p style="font-weight: 600; font-size: 18px">Totale contato: {{ Cents::format($expensesTotal) }}</p>
                <p class="warning" role="status" style="white-space: pre-line">{{ implode("\n", $doubleCounts) }}</p>
                <p class="negative" role="alert" style="white-space: pre-line">{{ implode("\n", $expenseErrors) }}</p>
                <div class="inline">
                    <button class="primary" wire:loading.attr="disabled" wire:target="saveExpenses">Salva</button>
                    <button type="button" wire:click="closeExpenses">Annulla</button>
                </div>
            </form>
        </x-billing.dialog>
    @endif
</div>
