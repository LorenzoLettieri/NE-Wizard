<?php

namespace App\Livewire\Billing;

use App\Domain\Billing\Cents;
use App\Domain\Billing\InvoiceKey;
use App\Domain\Billing\VatCode;
use App\Models\BillingContact;
use App\Models\Invoice;
use App\Services\Billing\BillingException;
use App\Services\Billing\DuplicateInvoiceException;
use App\Services\Billing\InvoiceData;
use App\Services\Billing\InvoiceWriter;
use App\Services\Billing\IssuedInvoices;
use App\Services\Billing\PdfArchive;
use App\Services\Treasury\TransactionMatching;
use App\Support\Billing\BillingClock;
use App\Support\Billing\BillingTab;
use App\Support\Billing\Wording;
use Carbon\CarbonImmutable;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Scheda "Emesse": le nostre fatture, importate o registrate a mano dal gestionale.
 */
class IssuedTab extends Tab
{
    use WithFileUploads;

    /** @var array<string, mixed>|null  campi della finestra aperta */
    public ?array $form = null;

    /** Fattura in modifica, null per una nuova */
    #[Locked]
    public ?int $editingId = null;

    #[Locked]
    public ?int $deletingId = null;

    public $pdf = null;

    public ?string $formError = null;

    protected function tab(): BillingTab
    {
        return BillingTab::Issued;
    }

    public function add(): void
    {
        $this->authorize('create', Invoice::class);
        $this->openForm(null, [
            'type' => 'TD01',
            'number' => '',
            'issued_on' => BillingClock::today()->toDateString(),
            'client' => '',
            'taxable' => '',
            'vat_code' => '22',
            'split_payment' => false,
            'term' => '60',
            'due_on' => '',
            'credited_number' => '',
            'description' => '',
            'is_collected' => false,
        ]);
    }

    public function edit(int $id): void
    {
        $invoice = $this->editable($id);
        $due = $invoice->dues->first();

        $this->openForm($invoice->id, [
            'type' => $invoice->isCreditNote() ? Invoice::CREDIT_NOTE_TYPE : 'TD01',
            'number' => $invoice->number,
            'issued_on' => $invoice->issued_on->toDateString(),
            'client' => $invoice->counterparty_name,
            'taxable' => $invoice->taxable_amount === null ? '' : Cents::plain(Cents::from($invoice->taxable_amount)),
            'vat_code' => $invoice->vat_code ?? '22',
            'split_payment' => $invoice->split_payment,
            'term' => Wording::termBetween($invoice->issued_on, $due?->due_on),
            'due_on' => $due?->due_on?->toDateString() ?? '',
            'credited_number' => $invoice->credited_invoice_number ?? '',
            'description' => $invoice->description ?? '',
            'is_collected' => $due?->isCollected() === true,
        ]);
    }

    public function closeForm(): void
    {
        $this->reset(['form', 'editingId', 'pdf', 'formError']);
    }

    public function save(IssuedInvoices $invoices, TransactionMatching $matching): void
    {
        $current = $this->editingId === null ? null : $this->editable($this->editingId);

        if ($current === null) {
            $this->authorize('create', Invoice::class);
        }

        $this->formError = $this->firstProblem();

        if ($this->form === null || $this->formError !== null) {
            return;
        }

        $isCollected = ! $this->isCreditNote() && (bool) $this->form['is_collected'];

        try {
            [$invoice, $newClient] = PdfArchive::transaction(function (PdfArchive $pdfs) use ($invoices, $current, $isCollected): array {
                $client = IssuedInvoices::client(trim((string) $this->form['client']));
                $data = $this->data($client, $current);
                $invoice = $current === null
                    ? $invoices->create($data, $this->user(), $isCollected)
                    : $invoices->update($current, $data, $isCollected, $this->user());

                if ($this->pdf instanceof TemporaryUploadedFile) {
                    $pdfs->put($invoice, $this->pdf, "Fattura {$invoice->issued_on->toDateString()} {$client->name} {$invoice->number}");
                }

                return [$invoice, $client->wasRecentlyCreated ? $client->name : null];
            });
        } catch (DuplicateInvoiceException) {
            $this->formError = 'Questa fattura è già presente: stesso numero e stesso anno.';

            return;
        } catch (BillingException $exception) {
            $this->formError = $exception->getMessage();

            return;
        }

        $wasCollected = $invoice->dues()->first()?->isCollected() === true;
        $matching->settleCited($this->user());
        $isFoundInBank = ! $wasCollected && $invoice->dues()->first()?->isCollected() === true;

        $this->closeForm();
        $this->say("Fattura {$invoice->number} salvata."
            .($isFoundInBank ? ' L\'ho trovata pagata nei movimenti della banca e segnata come incassata.' : '')
            .($newClient !== null ? " Ho aggiunto {$newClient} in rubrica." : ''));
    }

    public function askDelete(int $id): void
    {
        $this->authorize('delete', $invoice = $this->editable($id));
        $this->deletingId = $invoice->id;
    }

    public function cancelDelete(): void
    {
        $this->deletingId = null;
    }

    public function delete(InvoiceWriter $writer): void
    {
        if ($this->deletingId !== null) {
            $this->authorize('delete', $invoice = $this->editable($this->deletingId));
            $writer->delete($invoice);
            $this->reset(['deletingId', 'notice']);
        }
    }

    /** @param  array<string, mixed>  $form */
    private function openForm(?int $id, array $form): void
    {
        $this->closeForm();
        $this->editingId = $id;
        $this->form = $form;
    }

    /** Le fatture elettroniche importate valgono come sono: qui si toccano solo quelle registrate a mano */
    private function editable(int $id): Invoice
    {
        $invoice = $this->invoices()->with(['dues.payments'])->findOrFail($id);
        $this->authorize('update', $invoice);
        abort_if($invoice->hasLockedAmounts(), 403);

        return $invoice;
    }

    /** Le scadenze aggiunte a mano non sono fatture registrate: si vedono solo in "Scadenze fatture" */
    private function invoices()
    {
        return Invoice::query()->where('direction', Invoice::ISSUED)->where('source', '!=', Invoice::SOURCE_SCHEDULE);
    }

    private function isCreditNote(): bool
    {
        return ($this->form['type'] ?? null) === Invoice::CREDIT_NOTE_TYPE;
    }

    /** @return array{taxable: ?int, vat: int, total: int, payable: int, dueOn: ?CarbonImmutable} */
    private function totals(): array
    {
        $taxable = Cents::typed($this->form['taxable'] ?? null);
        $vat = VatCode::taxCents($taxable ?? 0, (string) ($this->form['vat_code'] ?? ''));
        $total = ($taxable ?? 0) + $vat;

        return [
            'taxable' => $taxable,
            'vat' => $vat,
            'total' => $total,
            'payable' => ($this->form['split_payment'] ?? false) ? $total - $vat : $total,
            'dueOn' => $this->isCreditNote() ? null : Wording::dueDate($this->form['issued_on'] ?? null, $this->form['term'] ?? null, $this->form['due_on'] ?? null),
        ];
    }

    private function firstProblem(): ?string
    {
        $text = fn (string $field): string => is_scalar($this->form[$field] ?? null) ? trim((string) $this->form[$field]) : '';
        $issuedOn = Wording::typedDate($text('issued_on'));
        $totals = $this->totals();

        return match (true) {
            $text('number') === '' || $text('client') === '' => 'Scrivi numero e cliente.',
            mb_strlen($text('number')) > 20 => 'Il numero è troppo lungo: massimo 20 caratteri.',
            mb_strlen($text('client')) > 80 => 'Il nome del cliente è troppo lungo: massimo 80 caratteri.',
            mb_strlen($text('description')) > 200 => 'La causale è troppo lunga: massimo 200 caratteri.',
            $totals['taxable'] === null || $totals['taxable'] <= 0 => 'L\'imponibile non è valido.',
            ! VatCode::isKnown($text('vat_code')) => 'Scegli l\'IVA dall\'elenco.',
            $issuedOn === null => 'La data non è valida.',
            $issuedOn->gt(BillingClock::today()) => 'La data non può essere futura.',
            ! $this->isCreditNote() && $text('term') === Wording::OTHER_DATE && $totals['dueOn'] === null => 'Scrivi la data di scadenza.',
            $totals['dueOn']?->lt($issuedOn) === true => 'La scadenza è prima della data della fattura.',
            $this->isCreditNote() && $text('credited_number') === '' => 'Scrivi il numero della fattura collegata.',
            $text('split_payment') !== '' && VatCode::rate($text('vat_code')) === 0 => 'Lo split payment non si usa con IVA a 0%.',
            $this->pdf !== null && ! $this->isPdf() => 'Il file allegato deve essere un PDF fino a 10 MB.',
            default => null,
        };
    }

    private function isPdf(): bool
    {
        return $this->pdf instanceof TemporaryUploadedFile && $this->pdf->getMimeType() === 'application/pdf' && $this->pdf->getSize() <= 10 * 1024 * 1024;
    }

    private function data(BillingContact $client, ?Invoice $current): InvoiceData
    {
        $totals = $this->totals();
        $isNote = $this->isCreditNote();
        $creditedNumber = $isNote ? trim((string) $this->form['credited_number']) : null;
        // Se numero e cliente non cambiano resta la fattura già collegata, senza cercarla di nuovo
        $isSameLink = $isNote && $current?->credited_invoice_id !== null && $current->billing_contact_id === $client->id
            && InvoiceKey::normalizeNumber((string) $current->credited_invoice_number) === InvoiceKey::normalizeNumber($creditedNumber);

        return new InvoiceData(
            direction: Invoice::ISSUED,
            documentType: $isNote ? Invoice::CREDIT_NOTE_TYPE : ($current === null || $current->isCreditNote() ? 'TD01' : $current->document_type),
            number: trim((string) $this->form['number']),
            issuedOn: Wording::typedDate($this->form['issued_on']),
            contactId: $client->id,
            totalCents: $totals['total'],
            payableCents: $totals['payable'],
            dues: $isNote ? [] : [IssuedInvoices::due($current, $totals['payable'], $totals['dueOn'])],
            taxableCents: $totals['taxable'],
            vatCents: $totals['vat'],
            vatCode: $this->form['vat_code'],
            splitPayment: (bool) $this->form['split_payment'],
            description: trim((string) $this->form['description']) ?: null,
            creditedNumber: $creditedNumber,
            creditedDate: $isSameLink ? $current->credited_invoice_date : null,
            creditedInvoiceId: $isSameLink ? $current->credited_invoice_id : null,
        );
    }

    public function render()
    {
        return view('livewire.billing.issued-tab', [
            'invoices' => $this->invoices()->with(['dues.payments', 'media'])->orderByDesc('issued_on')->orderByDesc('id')->get(),
            'canEdit' => $this->user()->can('create', Invoice::class),
            'canDelete' => $this->user()->can('delete', new Invoice),
            'editing' => $this->editingId === null ? null : Invoice::find($this->editingId),
            'deleting' => $this->deletingId === null ? null : Invoice::find($this->deletingId),
            'clients' => $this->form === null ? [] : BillingContact::query()->whereIn('role', ['cliente', 'entrambi'])->orderBy('name')->pluck('name'),
            'totals' => $this->form === null ? null : $this->totals(),
            'isCreditNote' => $this->isCreditNote(),
        ]);
    }
}
