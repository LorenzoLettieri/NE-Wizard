<?php

namespace Tests\Unit\Services\Billing;

use App\Domain\Billing\DueLine;
use App\Services\Billing\BillingException;
use App\Services\Billing\FatturaPaReader;
use App\Services\Billing\ParsedInvoice;
use PHPUnit\Framework\TestCase;
use Tests\Support\FatturaPaXml;

class FatturaPaReaderTest extends TestCase
{
    private function read(array $body = []): ParsedInvoice
    {
        return (new FatturaPaReader)->read(FatturaPaXml::issued($body))[0];
    }

    /** @return list<array{0: ?string, 1: int}> */
    private function dues(ParsedInvoice $invoice): array
    {
        return array_map(fn (DueLine $due) => [$due->dueOn?->toDateString(), $due->amountCents], $invoice->dues);
    }

    public function test_reads_a_plain_invoice(): void
    {
        $invoice = $this->read();

        $this->assertSame(['TD01', '1/A', '2026-11-01'], [$invoice->documentType, $invoice->number, $invoice->issuedOn->toDateString()]);
        $this->assertSame([100000, 22000, 122000, 122000], [$invoice->taxableCents, $invoice->vatCents, $invoice->totalCents, $invoice->payableCents]);
        $this->assertSame('22', $invoice->vatCode);
        $this->assertSame([['2026-12-01', 122000]], $this->dues($invoice));
        $this->assertSame(FatturaPaXml::CLIENT_VAT, $invoice->buyer->vatNumber);
        $this->assertSame('ABC1234', $invoice->buyer->sdiCode);
        $this->assertSame('Via Inventata 1', $invoice->buyer->address);
        $this->assertSame([], $invoice->warnings);
    }

    public function test_split_payment_and_withholding_reduce_the_payable_amount(): void
    {
        $split = $this->read(['split' => true, 'dues' => [['2026-12-01', '1000.00']]]);
        $this->assertTrue($split->splitPayment);
        $this->assertSame([122000, 100000], [$split->totalCents, $split->payableCents]);
        $this->assertSame([], $split->warnings);

        $withheld = $this->read(['withholding' => '200.00', 'dues' => [['2026-12-01', '1020.00']]]);
        $this->assertSame([20000, 102000], [$withheld->withholdingCents, $withheld->payableCents]);
    }

    public function test_reads_installments_and_reports_a_wrong_sum(): void
    {
        $dues = [['2026-12-01', '400.00'], ['2027-01-01', '400.00'], ['2027-02-01', '420.00']];
        $this->assertCount(3, $this->read(['dues' => $dues])->dues);

        $dues[2][1] = '400.00';
        $invoice = $this->read(['dues' => $dues]);
        $this->assertSame([['2026-12-01', 40000], ['2027-01-01', 40000], ['2027-02-01', 42000]], $this->dues($invoice));
        $this->assertStringContainsString('1.200,00 €', $invoice->warnings[0]);
    }

    public function test_same_payment_listed_for_several_bank_accounts_is_one_due(): void
    {
        $invoice = $this->read(['dues' => [['2026-12-01', '1220.00'], ['2026-12-01', '1220.00']]]);

        $this->assertSame([['2026-12-01', 122000]], $this->dues($invoice));
        $this->assertSame([], $invoice->warnings);
    }

    public function test_missing_payment_data_gives_a_due_without_date(): void
    {
        $this->assertSame([[null, 122000]], $this->dues($this->read(['dues' => []])));
    }

    public function test_credit_note_amounts_are_positive_and_linked(): void
    {
        $note = $this->read(['type' => 'TD04', 'taxable' => '-100.00', 'vat' => '-22.00', 'credited' => [['1/A', '2026-11-01']]]);

        $this->assertSame([12200, []], [$note->totalCents, $note->dues]);
        $this->assertSame(['1/A', '2026-11-01'], [$note->creditedNumber, $note->creditedDate->toDateString()]);

        $many = $this->read(['type' => 'TD04', 'credited' => [['1', '2026-11-01'], ['2', '2026-11-01']]]);
        $this->assertNull($many->creditedNumber);
        $this->assertCount(1, $many->warnings);
    }

    public function test_reads_a_batch_and_nature_codes(): void
    {
        $xml = FatturaPaXml::file(['name' => 'A', 'vat' => FatturaPaXml::OUR_VAT], ['name' => 'B', 'cf' => 'RSSMRA80A01H501U'], [
            ['number' => '1'],
            ['number' => '2', 'rate' => '0.00', 'nature' => 'N6.3', 'vat' => '0.00', 'dues' => []],
        ]);
        $invoices = (new FatturaPaReader)->read($xml);

        $this->assertSame(['1', '2'], array_column($invoices, 'number'));
        $this->assertSame('N6.3', $invoices[1]->vatCode);
        $this->assertSame('RSSMRA80A01H501U', $invoices[1]->buyer->taxCode);
    }

    public function test_other_xml_is_not_an_invoice(): void
    {
        $this->assertNull((new FatturaPaReader)->read('<?xml version="1.0"?><FileMetadati/>'));
    }

    public function test_refuses_external_entities(): void
    {
        $xml = str_replace('?><p:', '?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><p:', FatturaPaXml::issued());

        $this->expectExceptionMessage('DOCTYPE');
        (new FatturaPaReader)->read($xml);
    }

    public function test_refuses_an_entity_hidden_by_another_encoding(): void
    {
        $xml = str_replace(['UTF-8', '?><p:'], ['UTF-16', '?><!DOCTYPE x [<!ENTITY e "y">]><p:'], FatturaPaXml::issued());

        $this->expectException(BillingException::class);
        (new FatturaPaReader)->read("\xFF\xFE".mb_convert_encoding($xml, 'UTF-16LE', 'UTF-8'));
    }

    public function test_refuses_broken_or_incomplete_files(): void
    {
        foreach (['', '<a', FatturaPaXml::issued(['date' => '2026-13-40']), FatturaPaXml::issued(['total' => 'mille'])] as $xml) {
            try {
                (new FatturaPaReader)->read($xml);
                $this->fail('Il file andava rifiutato.');
            } catch (BillingException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
