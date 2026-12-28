<?php

namespace App\Livewire;

use App\Domain\Billing\Cents;
use App\Domain\Billing\DueLine;
use App\Domain\Billing\DueSchedule;
use App\Domain\Billing\VatCode;
use App\Livewire\Concerns\AuthorizesComponentAccess;
use App\Livewire\Concerns\HandlesMediaUploads;
use App\Livewire\Concerns\HasItalianValidation;
use App\Models\BillingContact;
use App\Models\Invoice;
use App\Models\InvoiceDue;
use App\Models\User;
use App\Services\Billing\BillingException;
use App\Services\Billing\DuplicateInvoiceException;
use App\Services\Billing\InvoiceData;
use App\Services\Billing\InvoiceWriter;
use App\Support\Billing\BillingClock;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Registra o modifica una fattura già emessa con il gestionale o ricevuta da un fornitore.
 * Il numero è quello del documento: NEwizard non lo assegna mai.
 */
class InvoiceForm extends Component
{
    use AuthorizesComponentAccess;
    use HandlesMediaUploads;
    use HasItalianValidation;
    use WithFileUploads;

    private const MAX_DUES = 36;

    #[Locked]
    public ?int $invoiceId = null;

    /** Fattura importata da XML: si modificano solo scadenze, causale e allegati */
    #[Locked]
    public bool $amountsLocked = false;

    public $direction = Invoice::ISSUED;

    public $document_type = 'TD01';

    public $number;

    public $issued_on;

    public $billing_contact_id;

    public $taxable_amount;

    /** Vuoto = più aliquote: l'IVA si scrive a mano */
    public $vat_code = '22';

    public $vat_amount;

    public $split_payment = false;

    public $withholding_amount;

    public $description;

    public $credited_invoice_id;

    public $credited_invoice_number;

    /** Giorni della prima scadenza, oppure "custom" quando le date sono scritte a mano */
    public $terms = '30';

    public $installments = 1;

    /** @var list<array{id: ?int, due_on: ?string, expected_on: ?string, amount: ?string}> */
    public array $dues = [];

    protected function canAccessComponent(User $user): bool
    {
        return $user->canEditInvoices();
    }

    public function mount(?Invoice $invoice = null): void
    {
        if ($invoice === null || ! $invoice->exists) {
            $this->issued_on = BillingClock::today()->toDateString();
            $this->initializeChunkedMediaUploads('invoice');
            $this->rebuildDues();

            return;
        }

        $this->authorize('update', $invoice);

        $this->invoiceId = $invoice->id;
        $this->amountsLocked = $invoice->hasLockedAmounts();
        $this->fill($invoice->only([
            'direction', 'document_type', 'number', 'billing_contact_id', 'taxable_amount', 'vat_amount', 'vat_code',
            'split_payment', 'description', 'credited_invoice_id', 'credited_invoice_number',
        ]));
        $this->vat_code = $invoice->vat_code ?? '';
        $this->issued_on = $invoice->issued_on->toDateString();
        $this->withholding_amount = Cents::from($invoice->withholding_amount) === 0 ? null : $invoice->withholding_amount;
        $this->terms = 'custom';
        $this->dues = $invoice->dues->map(fn (InvoiceDue $due) => [
            'id' => $due->id,
            'due_on' => $due->due_on?->toDateString(),
            'expected_on' => $due->expected_on?->toDateString(),
            'amount' => $due->amount,
        ])->values()->all();
        $this->installments = max(count($this->dues), 1);
        $this->initializeChunkedMediaUploads('invoice', $invoice->id);
    }

    #[On('billing-contact-saved')]
    public function useContact(int $id): void
    {
        if (! $this->amountsLocked) {
            $this->billing_contact_id = $id;
        }
    }

    public function updated(string $property): void
    {
        if ($property === 'billing_contact_id' || $property === 'direction') {
            $this->credited_invoice_id = null;
        }

        if (in_array($property, ['terms', 'installments', 'issued_on', 'taxable_amount', 'vat_code', 'vat_amount', 'split_payment', 'withholding_amount', 'document_type'], true)) {
            $this->rebuildDues();
        }
    }

    public function addDue(): void
    {
        if (count($this->dues) >= self::MAX_DUES) {
            return;
        }

        $missing = $this->totals()['payable'] - $this->duesCents();
        $this->terms = 'custom';
        $this->dues[] = ['id' => null, 'due_on' => null, 'expected_on' => null, 'amount' => $missing > 0 ? Cents::toDecimal($missing) : null];
        $this->installments = count($this->dues);
    }

    public function removeDue(int $index): void
    {
        unset($this->dues[$index]);
        $this->dues = array_values($this->dues);
        $this->terms = 'custom';
        $this->installments = max(count($this->dues), 1);
    }

    /**
     * Totali in centesimi, calcolati mentre si compila per confrontarli con il documento.
     *
     * @return array{taxable: int, vat: int, total: int, withholding: int, payable: int}
     */
    public function totals(): array
    {
        if ($this->amountsLocked) {
            $invoice = $this->invoice();

            return [
                'taxable' => Cents::from($invoice->taxable_amount),
                'vat' => Cents::from($invoice->vat_amount),
                'total' => Cents::from($invoice->total_amount),
                'withholding' => Cents::from($invoice->withholding_amount),
                'payable' => Cents::from($invoice->payable_amount),
            ];
        }

        $taxable = Cents::tryFrom($this->taxable_amount) ?? 0;
        $vat = $this->hasManualVat() ? (Cents::tryFrom($this->vat_amount) ?? 0) : VatCode::taxCents($taxable, (string) $this->vat_code);
        $withholding = Cents::tryFrom($this->withholding_amount) ?? 0;
        $total = $taxable + $vat;

        return [
            'taxable' => $taxable,
            'vat' => $vat,
            'total' => $total,
            'withholding' => $withholding,
            'payable' => $total - $withholding - ($this->split_payment ? $vat : 0),
        ];
    }

    public function save(InvoiceWriter $writer)
    {
        $this->validate();

        $invoice = $this->invoiceId === null ? null : $this->invoice();

        if ($invoice !== null) {
            $this->authorize('update', $invoice);
        }

        try {
            $saved = $invoice === null ? $writer->create($this->data()) : $writer->update($invoice, $this->data($invoice));
        } catch (DuplicateInvoiceException $exception) {
            $this->addError('number', $exception->getMessage());

            return null;
        } catch (BillingException $exception) {
            $this->addError('form', $exception->getMessage());

            return null;
        }

        if ($invoice === null) {
            $this->claimCompletedUploadSessions($saved);
        } else {
            $this->commitPendingMediaRemovals($saved);
        }

        session()->flash('success', $saved->documentLabel()." {$saved->number} ".($invoice === null ? 'registrata' : 'aggiornata').' con successo!');

        return $this->redirect(route('fatture.table'));
    }

    protected function rules(): array
    {
        $rules = [
            'description' => ['nullable', 'string', 'max:5000'],
            'dues' => ['array', 'max:'.self::MAX_DUES],
            'dues.*.due_on' => ['nullable', 'date_format:Y-m-d', ...($this->amountsLocked ? [] : ['after_or_equal:issued_on'])],
            'dues.*.expected_on' => ['nullable', 'date_format:Y-m-d'],
            'dues.*.amount' => ['required', 'decimal:0,2', 'min:0.01', 'max:9999999999.99'],
        ];

        if ($this->amountsLocked) {
            return $rules;
        }

        return $rules + [
            'direction' => ['required', Rule::in(array_keys(Invoice::DIRECTIONS))],
            'document_type' => ['required', Rule::in(array_keys(Invoice::DOCUMENT_TYPES))],
            'number' => ['required', 'string', 'max:50'],
            'issued_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.BillingClock::today()->toDateString()],
            'billing_contact_id' => ['required', 'integer', 'exists:billing_contacts,id'],
            'taxable_amount' => ['required', 'decimal:0,2', 'min:0.01', 'max:9999999999.99'],
            'vat_code' => ['nullable', 'string', 'max:10', function (string $attribute, mixed $value, \Closure $fail): void {
                // Un codice importato dal prototipo può non essere tra quelli proposti: resta valido se non cambia
                if (! VatCode::isKnown((string) $value) && $value !== $this->invoice()?->vat_code) {
                    $fail('Aliquota IVA non ammessa.');
                }
            }],
            'vat_amount' => $this->hasManualVat() ? ['required', 'decimal:0,2', 'min:0', 'max:9999999999.99'] : ['nullable'],
            'split_payment' => ['boolean', function (string $attribute, mixed $value, \Closure $fail): void {
                if ($value && $this->totals()['vat'] === 0) {
                    $fail('Lo split payment non si applica a una fattura senza IVA.');
                }
            }],
            'withholding_amount' => ['nullable', 'decimal:0,2', 'min:0', function (string $attribute, mixed $value, \Closure $fail): void {
                if ($this->totals()['payable'] < 0) {
                    $fail('La ritenuta supera il totale della fattura.');
                }
            }],
            'credited_invoice_id' => ['nullable', 'integer', 'exists:invoices,id'],
            'credited_invoice_number' => $this->isCreditNote()
                ? ['nullable', 'required_without:credited_invoice_id', 'string', 'max:50']
                : ['nullable'],
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'direction' => 'direzione',
            'document_type' => 'tipo di documento',
            'number' => 'numero',
            'issued_on' => 'data',
            'billing_contact_id' => 'contatto',
            'taxable_amount' => 'imponibile',
            'vat_amount' => 'IVA',
            'withholding_amount' => 'ritenuta',
            'credited_invoice_id' => 'fattura collegata',
            'credited_invoice_number' => 'fattura collegata',
            'description' => 'causale',
            'dues' => 'scadenze',
            'dues.*.due_on' => 'scadenza',
            'dues.*.expected_on' => 'data prevista',
            'dues.*.amount' => 'importo della rata',
        ];
    }

    private function data(?Invoice $invoice = null): InvoiceData
    {
        $dues = $this->isCreditNote() ? [] : array_map(fn (array $due) => new DueLine(
            Cents::from($due['amount']),
            filled($due['due_on'] ?? null) ? CarbonImmutable::parse($due['due_on']) : null,
            expectedOn: filled($due['expected_on'] ?? null) ? CarbonImmutable::parse($due['expected_on']) : null,
            id: isset($due['id']) ? (int) $due['id'] : null,
        ), array_values($this->dues));

        $totals = $this->totals();

        // Dati bloccati: si rileggono dalla fattura, qualunque cosa arrivi dal browser
        if ($this->amountsLocked) {
            return new InvoiceData(
                direction: $invoice->direction,
                documentType: $invoice->document_type,
                number: $invoice->number,
                issuedOn: $invoice->issued_on,
                contactId: $invoice->billing_contact_id,
                totalCents: $totals['total'],
                payableCents: $totals['payable'],
                dues: $dues,
                taxableCents: $invoice->taxable_amount === null ? null : $totals['taxable'],
                vatCents: $invoice->vat_amount === null ? null : $totals['vat'],
                withholdingCents: $totals['withholding'],
                vatCode: $invoice->vat_code,
                splitPayment: $invoice->split_payment,
                description: $this->description,
                creditedNumber: $invoice->credited_invoice_number,
                creditedDate: $invoice->credited_invoice_date,
                creditedInvoiceId: $invoice->credited_invoice_id,
            );
        }

        $credited = $this->isCreditNote() && $this->credited_invoice_id ? Invoice::find($this->credited_invoice_id) : null;

        return new InvoiceData(
            direction: $this->direction,
            documentType: $this->document_type,
            number: $this->number,
            issuedOn: CarbonImmutable::parse($this->issued_on),
            contactId: (int) $this->billing_contact_id,
            totalCents: $totals['total'],
            payableCents: $totals['payable'],
            dues: $dues,
            taxableCents: $totals['taxable'],
            vatCents: $totals['vat'],
            withholdingCents: $totals['withholding'],
            vatCode: $this->hasManualVat() ? null : $this->vat_code,
            splitPayment: (bool) $this->split_payment,
            description: $this->description,
            creditedNumber: $credited?->number ?? ($this->isCreditNote() ? $this->credited_invoice_number : null),
            creditedDate: $credited?->issued_on,
            creditedInvoiceId: $credited?->id,
        );
    }

    /**
     * Ricalcola le rate dai termini scelti. Con le date scritte a mano si aggiorna solo l'importo
     * di una rata unica: più rate restano come sono e il form mostra la differenza.
     */
    private function rebuildDues(): void
    {
        if ($this->isCreditNote()) {
            $this->dues = [];

            return;
        }

        $payable = $this->totals()['payable'];

        if (! ctype_digit((string) $this->terms)) {
            if ($this->dues === []) {
                $this->dues = [['id' => null, 'due_on' => null, 'expected_on' => null, 'amount' => null]];
            }

            if (count($this->dues) === 1 && $payable > 0) {
                $this->dues[0]['amount'] = Cents::toDecimal($payable);
            }

            return;
        }

        $issuedOn = CarbonImmutable::canBeCreatedFromFormat((string) $this->issued_on, 'Y-m-d')
            ? CarbonImmutable::parse($this->issued_on)
            : BillingClock::today();
        $this->installments = min(max((int) $this->installments, 1), self::MAX_DUES);
        $terms = array_map(fn (int $index) => (int) $this->terms + 30 * $index, range(0, $this->installments - 1));

        $this->dues = array_map(fn (DueLine $line, int $index) => [
            // Le rate già esistenti restano le stesse, con i loro pagamenti
            'id' => $this->dues[$index]['id'] ?? null,
            'due_on' => $line->dueOn->toDateString(),
            'expected_on' => $this->dues[$index]['expected_on'] ?? null,
            'amount' => $payable > 0 ? Cents::toDecimal($line->amountCents) : null,
        ], $lines = DueSchedule::installments($issuedOn, $terms, max($payable, 0)), array_keys($lines));
    }

    private function isCreditNote(): bool
    {
        return $this->document_type === Invoice::CREDIT_NOTE_TYPE;
    }

    private function hasManualVat(): bool
    {
        return blank($this->vat_code);
    }

    private function duesCents(): int
    {
        return array_sum(array_map(fn (array $due) => Cents::tryFrom($due['amount'] ?? null) ?? 0, $this->dues));
    }

    private function invoice(): ?Invoice
    {
        return $this->invoiceId === null ? null : Invoice::with(['media', 'dues.payments'])->findOrFail($this->invoiceId);
    }

    public function render()
    {
        $totals = $this->totals();

        return view('livewire.invoice-form', [
            'invoice' => $this->invoice(),
            'totals' => $totals,
            'duesDifference' => $totals['payable'] - $this->duesCents(),
            'isCreditNote' => $this->isCreditNote(),
            'hasManualVat' => $this->hasManualVat(),
            'vatOptions' => VatCode::options() + (filled($this->vat_code) ? [$this->vat_code => VatCode::label($this->vat_code)] : []),
            'creditableInvoices' => $this->isCreditNote() && $this->billing_contact_id
                ? Invoice::query()->invoicesOnly()
                    ->where('direction', $this->direction)
                    ->where('billing_contact_id', $this->billing_contact_id)
                    ->orderByDesc('issued_on')
                    ->limit(200)
                    ->get(['id', 'number', 'issued_on', 'total_amount'])
                : collect(),
            'contactName' => $this->amountsLocked ? BillingContact::find($this->billing_contact_id)?->name : null,
        ]);
    }
}
