<?php

namespace App\Exports;

use App\Domain\Billing\Cents;
use App\Domain\Billing\InvoiceBalance;
use App\Domain\Billing\VatCode;
use App\Models\Invoice;
use Illuminate\Support\Carbon;
use Maatwebsite\Excel\Concerns\Exportable;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class InvoicesExport extends DefaultValueBinder implements FromQuery, ShouldAutoSize, WithColumnFormatting, WithCustomValueBinder, WithHeadings, WithMapping, WithStrictNullComparison, WithStyles
{
    use Exportable;

    public function __construct(private readonly string $start, private readonly string $end, private readonly ?string $direction = null) {}

    /**
     * Le stringhe restano testo: un numero come "001" non perde gli zeri e un nome che inizia con "="
     * arrivato da un file esterno non diventa una formula.
     */
    public function bindValue(Cell $cell, $value)
    {
        if (is_string($value)) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }

    public function query()
    {
        return Invoice::query()
            ->with(['dues.payments', 'creditApplications', 'contact'])
            ->whereBetween('issued_on', [Carbon::parse($this->start)->toDateString(), Carbon::parse($this->end)->toDateString()])
            ->when($this->direction, fn ($query) => $query->where('direction', $this->direction))
            ->orderBy('issued_on')
            ->orderBy('id');
    }

    public function headings(): array
    {
        return [
            'Data', 'Direzione', 'Tipo', 'Numero', 'Contatto', 'Partita IVA', 'Imponibile', 'IVA', 'Codice IVA', 'Split payment',
            'Ritenuta', 'Totale', 'Da saldare', 'Pagato', 'Residuo', 'Stato', 'Prossima scadenza', 'Causale',
        ];
    }

    /** @param  Invoice  $row */
    public function map($row): array
    {
        $balance = $row->balance();
        $amount = fn (string $attribute) => $row->{$attribute} === null ? null : $row->signedCents($attribute) / 100;

        return [
            Date::PHPToExcel($row->issued_on),
            Invoice::DIRECTIONS[$row->direction],
            $row->documentLabel(),
            $row->number,
            $row->counterparty_name,
            $row->counterparty_vat,
            $amount('taxable_amount'),
            $amount('vat_amount'),
            VatCode::label($row->vat_code),
            $row->split_payment ? 'SI' : 'NO',
            $amount('withholding_amount'),
            $amount('total_amount'),
            $amount('payable_amount'),
            $balance->paidCents() / 100,
            ($row->isCreditNote() ? -$row->unappliedCreditCents() : $balance->residualCents()) / 100,
            $row->isCreditNote() ? 'Nota di credito' : InvoiceBalance::label($balance->status(), $row->isReceived()).($balance->isOverdue() ? ' (scaduta)' : ''),
            $balance->nextDueOn() === null ? null : Date::PHPToExcel($balance->nextDueOn()),
            $row->description,
        ];
    }

    public function columnFormats(): array
    {
        return array_fill_keys(['A', 'Q'], NumberFormat::FORMAT_DATE_DDMMYYYY)
            + array_fill_keys(['G', 'H', 'K', 'L', 'M', 'N', 'O'], NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1);
    }

    public function styles(Worksheet $sheet): array
    {
        return [1 => ['font' => ['bold' => true]]];
    }
}
