@php
    use App\Domain\Billing\Cents;
@endphp
<div class="modal-content">
    <div class="modal-header">
        <h5 class="modal-title">{{ $due ? 'Fattura '.$due->invoice->number.' · '.$due->invoice->counterparty_name : 'Pagamenti' }}</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
    </div>
    <div class="modal-body">
        @if ($due)
            <dl class="row mb-4">
                <div class="col-4"><dt class="small text-body-secondary fw-normal">Scadenza</dt><dd class="fw-semibold mb-0">{{ $due->due_on?->format('d/m/Y') ?? 'Non indicata' }}</dd></div>
                <div class="col-4"><dt class="small text-body-secondary fw-normal">Importo della rata</dt><dd class="fw-semibold mb-0">{{ Cents::format(Cents::from($due->amount)) }}</dd></div>
                <div class="col-4"><dt class="small text-body-secondary fw-normal">Residuo</dt><dd class="fw-semibold mb-0">{{ Cents::format($residual) }}</dd></div>
            </dl>

            <h6>Pagamenti registrati</h6>
            @error('payments') <div class="text-danger small">{{ $message }}</div> @enderror
            <ul class="list-group mb-4">
                @forelse ($due->payments as $payment)
                    <li class="list-group-item d-flex justify-content-between align-items-center" wire:key="payment-{{ $payment->id }}">
                        <span>
                            {{ Cents::format(Cents::from($payment->amount)) }}
                            <span class="text-body-secondary">
                                {{ $payment->paid_on ? 'il '.$payment->paid_on->format('d/m/Y') : 'data sconosciuta' }}
                                @if ($payment->isCreditNote()) · nota di credito {{ $payment->creditNote?->number }} @elseif ($payment->isFromBank()) · dalla banca @elseif ($payment->user) · {{ $payment->user->name }} @endif
                            </span>
                        </span>
                        @unless ($payment->isFromBank())
                            <button type="button" class="btn btn-sm btn-outline-danger" wire:click="removePayment({{ $payment->id }})" wire:confirm="Annullare questo pagamento?">Annulla</button>
                        @endunless
                    </li>
                @empty
                    <li class="list-group-item text-body-secondary">Nessun pagamento.</li>
                @endforelse
            </ul>

            @if ($residual > 0)
                <h6>{{ $due->invoice->isReceived() ? 'Registra un pagamento' : 'Registra un incasso' }}</h6>
                <form wire:submit="savePayment" class="row g-3 align-items-start mb-4">
                    <x-billing.field name="amount" label="Importo (€)" type="number" step="0.01" min="0.01" class="col-md-5" />
                    <x-billing.field name="paid_on" label="Data" type="date" class="col-md-4" />
                    <div class="col-md-3 d-grid">
                        <label class="form-label d-none d-md-block">&nbsp;</label>
                        <button type="submit" class="btn btn-success" wire:loading.attr="disabled">Registra</button>
                    </div>
                </form>

                @if ($creditNotes->isNotEmpty())
                    <h6>Usa una nota di credito</h6>
                    <form wire:submit="applyCreditNote" class="row g-3 align-items-start mb-4">
                        <x-billing.field name="credit_note_id" label="Note con importo ancora disponibile" class="col-md-9">
                            <select class="form-select" wire:model="credit_note_id" aria-label="Nota di credito">
                                <option value="">-- Seleziona --</option>
                                @foreach ($creditNotes as $note)
                                    <option value="{{ $note->id }}">{{ $note->number }} del {{ $note->issued_on->format('d/m/Y') }} · restano {{ Cents::format($note->unappliedCreditCents()) }}</option>
                                @endforeach
                            </select>
                        </x-billing.field>
                        <div class="col-md-3 d-grid">
                            <label class="form-label d-none d-md-block">&nbsp;</label>
                            <button type="submit" class="btn btn-outline-primary">Applica</button>
                        </div>
                    </form>
                @endif

                <h6>Data prevista</h6>
                <form wire:submit="saveExpectedDate" class="row g-3 align-items-start">
                    <x-billing.field name="expected_on" label="Quando ti aspetti il pagamento, se diverso dalla scadenza" type="date" class="col-md-9" />
                    <div class="col-md-3 d-grid">
                        <label class="form-label d-none d-md-block">&nbsp;</label>
                        <button type="submit" class="btn btn-outline-primary">Salva data</button>
                    </div>
                </form>
            @endif
        @endif
    </div>
    <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Chiudi</button>
    </div>
</div>
