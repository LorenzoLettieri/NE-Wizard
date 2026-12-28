@php
    use App\Domain\Billing\Cents;
    use App\Domain\Billing\VatCode;
@endphp
<div class="modal-content">
    <div class="modal-header">
        <h5 class="modal-title">{{ $invoice ? $invoice->documentLabel().' '.$invoice->number : 'Dettaglio fattura' }}</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
    </div>
    <div class="modal-body">
        @if ($invoice)
            <div class="mb-3">@include('invoices.status-badge', ['invoice' => $invoice])</div>

            <dl class="row mb-0">
                <dt class="col-sm-3">Contatto</dt>
                <dd class="col-sm-9">{{ $invoice->counterparty_name }}{{ $invoice->counterparty_vat ? ' · P. IVA '.$invoice->counterparty_vat : '' }}</dd>
                <dt class="col-sm-3">Direzione</dt>
                <dd class="col-sm-9">{{ \App\Models\Invoice::DIRECTIONS[$invoice->direction] }}</dd>
                <dt class="col-sm-3">Data</dt>
                <dd class="col-sm-9">{{ $invoice->issued_on->format('d/m/Y') }}</dd>
                @if ($invoice->taxable_amount !== null)
                    <dt class="col-sm-3">Imponibile</dt>
                    <dd class="col-sm-9">{{ Cents::format($invoice->signedCents('taxable_amount')) }}</dd>
                    <dt class="col-sm-3">IVA</dt>
                    <dd class="col-sm-9">{{ Cents::format($invoice->signedCents('vat_amount')) }} <span class="text-body-secondary">({{ VatCode::label($invoice->vat_code) }}{{ $invoice->split_payment ? ', split payment' : '' }})</span></dd>
                @endif
                @if (Cents::from($invoice->withholding_amount) > 0)
                    <dt class="col-sm-3">Ritenuta</dt>
                    <dd class="col-sm-9">{{ Cents::format(Cents::from($invoice->withholding_amount)) }}</dd>
                @endif
                <dt class="col-sm-3">Totale</dt>
                <dd class="col-sm-9 fw-semibold">{{ Cents::format($invoice->signedCents('total_amount')) }}</dd>
                <dt class="col-sm-3">{{ $invoice->isReceived() ? 'Da pagare' : 'Da incassare' }}</dt>
                <dd class="col-sm-9">{{ Cents::format($invoice->signedCents('payable_amount')) }}</dd>
                @if ($invoice->description)
                    <dt class="col-sm-3">Causale</dt>
                    <dd class="col-sm-9 text-break">{{ $invoice->description }}</dd>
                @endif
                @if ($invoice->isCreditNote())
                    <dt class="col-sm-3">Fattura collegata</dt>
                    <dd class="col-sm-9">
                        @if ($invoice->creditedInvoice)
                            {{ $invoice->creditedInvoice->number }} del {{ $invoice->creditedInvoice->issued_on->format('d/m/Y') }}
                        @elseif ($invoice->credited_invoice_number)
                            {{ $invoice->credited_invoice_number }} <span class="text-body-secondary">(non ancora registrata)</span>
                        @else
                            -
                        @endif
                    </dd>
                @elseif ($invoice->creditNotes->isNotEmpty())
                    <dt class="col-sm-3">Note di credito</dt>
                    <dd class="col-sm-9">{{ $invoice->creditNotes->pluck('number')->implode(', ') }}</dd>
                @endif
            </dl>

            @if ($invoice->dues->isNotEmpty())
                <h6 class="mt-4">Scadenze e pagamenti</h6>
                <div class="overflow-auto">
                    <table class="table table-sm align-middle mb-0">
                        <thead><tr><th>Scadenza</th><th class="text-end">Importo</th><th>Pagamenti</th><th class="text-end">Residuo</th></tr></thead>
                        <tbody>
                            @foreach ($invoice->dues as $due)
                                <tr>
                                    <td>{{ $due->due_on?->format('d/m/Y') ?? 'Senza scadenza' }}</td>
                                    <td class="text-end">{{ Cents::format(Cents::from($due->amount)) }}</td>
                                    <td>
                                        @forelse ($due->payments as $payment)
                                            <div class="small">
                                                {{ $payment->paid_on?->format('d/m/Y') ?? 'Data sconosciuta' }}: {{ Cents::format(Cents::from($payment->amount)) }}
                                                @if ($payment->isCreditNote())
                                                    <span class="text-body-secondary">(nota di credito {{ $payment->creditNote?->number }})</span>
                                                @elseif ($payment->isFromBank())
                                                    <span class="text-body-secondary">(dalla banca)</span>
                                                @endif
                                            </div>
                                        @empty
                                            <span class="text-body-secondary">-</span>
                                        @endforelse
                                    </td>
                                    <td class="text-end">{{ Cents::format($due->residualCents()) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            <h6 class="mt-4">Allegati</h6>
            @forelse ($invoice->media as $media)
                <div>
                    <a href="{{ route('media.download', $media) }}" target="_blank" class="btn btn-sm btn-outline-primary mb-1">
                        <i class="bi bi-download"></i> {{ $media->file_name }}
                    </a>
                </div>
            @empty
                <p class="text-body-secondary small mb-0">Nessun allegato caricato.</p>
            @endforelse
        @endif
    </div>
    <div class="modal-footer">
        @if ($invoice)
            @can('update', $invoice)
                <a class="btn btn-primary" href="{{ route('fatture.edit', $invoice) }}">Modifica</a>
            @endcan
        @endif
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Chiudi</button>
    </div>
</div>
