@php
    use App\Domain\Billing\Cents;
@endphp
<div class="modal-content">
    <div class="modal-header">
        <h5 class="modal-title">{{ $transaction ? ($transaction->isIncoming() ? 'Entrata' : 'Uscita').' del '.$transaction->booked_on->format('d/m/Y') : 'Movimento' }}</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
    </div>
    <div class="modal-body">
        @if ($transaction)
            <p class="text-break mb-2">{{ $transaction->description }}</p>
            <dl class="row mb-3">
                <div class="col-4"><dt class="small text-body-secondary fw-normal">Conto</dt><dd class="fw-semibold mb-0">{{ $transaction->account->name }}</dd></div>
                <div class="col-4"><dt class="small text-body-secondary fw-normal">Importo</dt><dd class="fw-semibold mb-0">{{ Cents::format($transaction->cents()) }}</dd></div>
                <div class="col-4"><dt class="small text-body-secondary fw-normal">Non abbinato a fatture</dt><dd class="fw-semibold mb-0">{{ Cents::format($transaction->unmatchedCents()) }}</dd></div>
            </dl>
            @error('form') <div class="alert alert-danger" role="alert">{{ $message }}</div> @enderror

            @if ($transaction->payments->isNotEmpty())
                <h6>Fatture abbinate</h6>
                <ul class="list-group mb-4">
                    @foreach ($transaction->payments as $payment)
                        <li class="list-group-item d-flex justify-content-between align-items-center" wire:key="payment-{{ $payment->id }}">
                            <span>{{ $payment->due->invoice->number }} · {{ $payment->due->invoice->counterparty_name }}: {{ Cents::format(Cents::from($payment->amount)) }}</span>
                            <button type="button" class="btn btn-sm btn-outline-danger" wire:click="removePayment({{ $payment->id }})" wire:confirm="Annullare questo abbinamento?">Annulla</button>
                        </li>
                    @endforeach
                </ul>
            @endif

            @if (! $transaction->is_internal_transfer && ! $transaction->isExpectedExpense() && $transaction->unmatchedCents() > 0)
                <h6>{{ $transaction->isIncoming() ? 'Quali fatture ha pagato il cliente?' : 'Quali fatture ricevute hai pagato?' }}</h6>
                <input type="search" class="form-control mb-2" placeholder="Cerca numero o contatto" aria-label="Cerca numero o contatto" wire:model.live.debounce.400ms="search">
                <form wire:submit="match">
                    <div class="overflow-auto mb-2" style="max-height: 40vh">
                        <table class="table table-sm align-middle mb-0">
                            <thead><tr><th></th><th>Fattura</th><th>Contatto</th><th>Scadenza</th><th class="text-end">Residuo</th><th style="width: 9rem">Importo (€)</th></tr></thead>
                            <tbody>
                                @forelse ($dues as $row)
                                    @php $due = $row['due']; $isChosen = isset($amounts[$due->id]); @endphp
                                    <tr wire:key="due-{{ $due->id }}">
                                        <td><input type="checkbox" class="form-check-input" aria-label="Fattura {{ $due->invoice->number }}" @checked($isChosen) wire:click="toggleDue({{ $due->id }})"></td>
                                        <td>{{ $due->invoice->number }} @if ($row['isCited']) <span class="badge rounded-pill text-bg-success">citata</span> @endif</td>
                                        <td>{{ $due->invoice->counterparty_name }}</td>
                                        <td class="text-nowrap">{{ $due->due_on?->format('d/m/Y') ?? '-' }}</td>
                                        <td class="text-end text-nowrap">{{ Cents::format($due->residualCents()) }}</td>
                                        <td>
                                            @if ($isChosen)
                                                <input type="number" step="0.01" min="0.01" class="form-control form-control-sm @error("amounts.{$due->id}") is-invalid @enderror" aria-label="Importo per la fattura {{ $due->invoice->number }}" wire:model.live.debounce.400ms="amounts.{{ $due->id }}">
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr><td colspan="6" class="text-body-secondary">Nessuna fattura da saldare{{ $search !== '' ? ' con questa ricerca' : '' }}.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                    @if ($hiddenDues > 0)
                        <p class="small text-body-secondary">Altre {{ $hiddenDues }} rate non mostrate: usa la ricerca.</p>
                    @endif
                    @error('amounts.*') <div class="text-danger small">{{ $message }}</div> @enderror
                    @if ($amounts !== [])
                        <div class="d-flex justify-content-between align-items-center mb-4">
                            <span class="{{ $chosenCents > $transaction->unmatchedCents() ? 'text-danger' : 'text-body-secondary' }}">
                                Scelti {{ Cents::format($chosenCents) }} su {{ Cents::format($transaction->unmatchedCents()) }}
                            </span>
                            <button type="submit" class="btn btn-success" wire:loading.attr="disabled">Abbina</button>
                        </div>
                    @endif
                </form>
            @endif

            @if ($transaction->transfer)
                <h6 class="mt-3">Bonifico collegato</h6>
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <span>{{ $transaction->transfer->beneficiary_name }}, disposto il {{ $transaction->transfer->ordered_on->format('d/m/Y') }}</span>
                    <button type="button" class="btn btn-sm btn-outline-danger" wire:click="unlinkTransfer" wire:confirm="Scollegare il bonifico?">Scollega</button>
                </div>
            @elseif ($transfers->isNotEmpty())
                <h6 class="mt-3">Bonifici in attesa dello stesso importo</h6>
                <ul class="list-group mb-3">
                    @foreach ($transfers as $transfer)
                        <li class="list-group-item d-flex justify-content-between align-items-center" wire:key="transfer-{{ $transfer->id }}">
                            <span>{{ $transfer->beneficiary_name }}, disposto il {{ $transfer->ordered_on->format('d/m/Y') }}</span>
                            <button type="button" class="btn btn-sm btn-outline-primary" wire:click="linkTransfer({{ $transfer->id }})">Collega</button>
                        </li>
                    @endforeach
                </ul>
            @endif

            @if ($transaction->isExpectedExpense())
                <h6 class="mt-3">Spesa prevista collegata</h6>
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <span>{{ $transaction->recurringMonth ? $transaction->recurringMonth->expense->name.', '.$transaction->recurringMonth->month->locale('it')->translatedFormat('F Y') : $transaction->plannedExpense->description }}</span>
                    <button type="button" class="btn btn-sm btn-outline-danger" wire:click="unlinkExpense" wire:confirm="Scollegare la spesa? Tornerà nella previsione di cassa.">Scollega</button>
                </div>
            @elseif ($expenses !== [])
                <h6 class="mt-3">È una spesa della previsione di cassa?</h6>
                <form wire:submit="linkExpense" class="row g-3 align-items-end mb-3">
                    <x-billing.field name="expense_key" label="Voce ricorrente o spesa presunta" class="col-md-6">
                        <select class="form-select" wire:model.live="expense_key" aria-label="Spesa prevista">
                            <option value="">-- Seleziona --</option>
                            @foreach ($expenses as $key => $label)
                                <option value="{{ $key }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </x-billing.field>
                    @if (str_starts_with((string) $expense_key, 'r'))
                        <x-billing.field name="expense_month" label="Mese pagato" type="month" class="col-md-3" />
                    @endif
                    <div class="col-md-3 d-grid ms-auto"><button type="submit" class="btn btn-outline-primary">Collega</button></div>
                </form>
            @endif

            <h6 class="mt-3">Altri dati</h6>
            <form wire:submit="saveDetails" class="row g-3 align-items-end">
                @if (! $transaction->isIncoming())
                    <x-billing.field name="expense_category_id" label="Categoria di spesa" class="col-md-5">
                        <select class="form-select" wire:model="expense_category_id" aria-label="Categoria di spesa">
                            <option value="">-- Nessuna --</option>
                            @foreach ($categories as $id => $name)
                                <option value="{{ $id }}">{{ $name }}</option>
                            @endforeach
                        </select>
                    </x-billing.field>
                @endif
                <div class="col-md-4">
                    <div class="form-check mb-2">
                        <input type="checkbox" class="form-check-input" id="is-internal-transfer" wire:model="is_internal_transfer">
                        <label class="form-check-label" for="is-internal-transfer">Giro tra conti propri</label>
                    </div>
                </div>
                <div class="col-md-3 d-grid"><button type="submit" class="btn btn-outline-primary">Salva</button></div>
            </form>
        @endif
    </div>
    <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Chiudi</button>
    </div>
</div>
