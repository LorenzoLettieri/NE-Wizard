<?php

namespace Tests\Unit\Domain\Treasury;

use App\Domain\Treasury\Pdf\ReceiptDraft;
use App\Domain\Treasury\Pdf\TransferReceiptReader;
use PHPUnit\Framework\TestCase;
use Tests\Support\PdfPages;

class TransferReceiptReaderTest extends TestCase
{
    private const IBAN = 'IT60X0542811101000000123456';

    private const OTHER_IBAN = 'IT51X0300203280000400162854';

    public function test_reads_every_transfer_of_a_payment_slip(): void
    {
        $drafts = TransferReceiptReader::read((new PdfPages)->page()
            ->row(800, [40 => 'Numero distinta: 4512'])
            ->row(790, [40 => 'Data esecuzione: 03/12/2026'])
            ->row(780, [40 => 'Stato distinta: Eseguita'])
            ->row(770, [40 => 'IBAN: '.self::OTHER_IBAN])
            ->row(740, [40 => 'Causale', 220 => 'Beneficiario / Riferimenti', 380 => 'Avviso', 430 => 'Esito VOP', 540 => 'Importo'])
            ->row(720, [40 => 'IBAN '.self::IBAN, 220 => 'MARIO', 430 => 'Corrisponde', 540 => '700,00'])
            ->row(710, [220 => 'ROSSI'])
            ->row(700, [220 => 'Compenso novembre 2026'])
            ->row(680, [40 => 'IBAN '.self::OTHER_IBAN, 220 => 'Fornitore Esempio SRL', 430 => 'Non corrisponde', 540 => '1.220,00'])
            ->row(670, [220 => 'Fattura 118/A,'])
            ->row(660, [220 => 'saldo'])
            ->row(640, [40 => 'TOTALE DISTINTA', 540 => '1.920,00'])
            ->document());

        $this->assertCount(2, $drafts);
        [$first, $second] = $drafts;
        $this->assertSame(['MARIO ROSSI', self::IBAN, 70000, '2026-12-03', 'Compenso novembre 2026', '4512/1', 'Eseguita'], [
            $first->beneficiary, $first->iban, $first->cents, $first->orderedOn, $first->description, $first->reference, $first->bankStatus,
        ]);
        $this->assertSame(['Fornitore Esempio SRL', 122000, '4512/2', self::OTHER_IBAN], [$second->beneficiary, $second->cents, $second->reference, $second->orderingIban]);
        $this->assertSame([false, true], [$first->payeeMismatch(), $second->payeeMismatch()]);
    }

    public function test_reads_a_receipt_by_its_labels(): void
    {
        $draft = $this->single((new PdfPages)->page()
            ->row(800, [40 => 'Ordinante', 200 => 'Azienda Prova Srl'])
            ->row(785, [40 => 'Conto di addebito', 200 => self::OTHER_IBAN])
            ->row(760, [40 => 'Beneficiario', 200 => 'Mario Rossi'])
            ->row(745, [40 => 'IBAN beneficiario', 200 => 'IT60 X054 2811 1010 0000 0123 456'])
            ->row(730, [40 => 'Importo', 200 => '1.250,00 EUR'])
            ->row(715, [40 => 'Data di esecuzione', 200 => '04/12/2026'])
            ->row(700, [40 => 'Causale', 200 => 'Fattura 12 del'])
            ->row(690, [200 => '01/12/2026'])
            ->row(670, [40 => 'CRO: 12345678901']));

        $this->assertSame(['Mario Rossi', self::IBAN, 125000, '2026-12-04', 'Fattura 12 del 01/12/2026', '12345678901'], [
            $draft->beneficiary, $draft->iban, $draft->cents, $draft->orderedOn, $draft->description, $draft->reference,
        ]);
    }

    public function test_values_can_be_under_the_label_and_the_sender_iban_is_ignored(): void
    {
        $draft = $this->single((new PdfPages)->page()
            ->row(800, [40 => 'Dati ordinante'])
            ->row(790, [40 => self::OTHER_IBAN])
            ->row(750, [40 => 'Dati del beneficiario'])
            ->row(740, [40 => 'Nome'])
            ->row(730, [40 => 'Fornitore Esempio'])
            ->row(720, [40 => self::IBAN]));

        $this->assertSame(['Fornitore Esempio', self::IBAN, null, null], [$draft->beneficiary, $draft->iban, $draft->cents, $draft->orderedOn]);
    }

    private function single(PdfPages $pages): ReceiptDraft
    {
        $drafts = TransferReceiptReader::read($pages->document());
        $this->assertCount(1, $drafts);

        return $drafts[0];
    }
}
