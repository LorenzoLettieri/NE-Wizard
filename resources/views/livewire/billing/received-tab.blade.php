@php
    use App\Domain\Billing\Cents;
    use App\Models\Invoice;
    use App\Support\Billing\BillingTab;
    use App\Support\Billing\Wording;
@endphp
<div x-data="{ search: '' }">
    <x-billing.notice :text="$notice" :is-error="$noticeIsError" />

    @if ($canImport)
        <div class="inline" style="margin-bottom: 12px"><a class="button" href="{{ BillingTab::Import->url() }}">Importa lo ZIP dell'Agenzia</a></div>
    @endif
    <label style="max-width: 420px; margin-bottom: 12px">Cerca fornitore o numero<input type="search" x-model="search"></label>

    @forelse ($suppliers as $invoices)
        @php
            $supplier = $invoices->first()->contact;
        @endphp
        <details open data-search="{{ mb_strtolower($supplier->name.' '.$invoices->pluck('number')->implode(' ')) }}" x-show="$el.dataset.search.includes(search.toLowerCase())">
            <summary>
                <span>{{ $supplier->name }} <span class="muted">P.IVA {{ $supplier->vat_number ?? $supplier->tax_code }}, fatture: {{ $invoices->count() }}</span></span>
                <span class="num">{{ Cents::format($invoices->sum(fn (Invoice $invoice) => $invoice->signedCents('total_amount'))) }}</span>
            </summary>
            <table class="stack detail">
                <thead>
                    <tr><th>Numero</th><th>Data</th><th>Scadenza</th><th class="num">Totale</th><th class="num">Da pagare</th>@if ($payments)<th>Pagamento</th>@endif<th>Azioni</th></tr>
                </thead>
                <tbody>
                    @foreach ($invoices as $invoice)
                        <tr>
                            <td data-label="Numero">{{ $invoice->number }}@if ($note = $invoice->hasLockedAmounts() ? $invoice->source_file : ($invoice->description ?? $invoice->source_file))<div class="muted">{{ $note }}</div>@endif</td>
                            <td data-label="Data">{{ Wording::date($invoice->issued_on) }}</td>
                            <td data-label="Scadenza">{{ Wording::date($invoice->dues->last()?->due_on) }}</td>
                            <td data-label="Totale" class="num">{{ Cents::format($invoice->signedCents('total_amount')) }}</td>
                            <td data-label="Da pagare" class="num">{{ $invoice->isCreditNote() ? '' : Cents::format(Cents::from($invoice->payable_amount)) }}</td>
                            @if ($payments)
                                <td data-label="Pagamento">
                                    @unless ($invoice->isCreditNote())
                                        <x-billing.supplier-payment :$invoice :transfer="$payments->transferFor($invoice)" :$transfers :$contacts />
                                    @endunless
                                </td>
                            @endif
                            <td data-label="Azioni">@if ($invoice->media->isNotEmpty())<a class="button" href="{{ route('media.download', $invoice->media->last()) }}">Scarica PDF</a>@endif</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </details>
    @empty
        <p>Nessuna fattura ricevuta.</p>
    @endforelse
</div>
