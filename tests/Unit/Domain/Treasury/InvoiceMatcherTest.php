<?php

namespace Tests\Unit\Domain\Treasury;

use App\Domain\Treasury\BankMovement;
use App\Domain\Treasury\InvoiceCitation;
use App\Domain\Treasury\InvoiceMatcher;
use App\Domain\Treasury\MatchProposal;
use App\Domain\Treasury\OpenDue;
use App\Domain\Treasury\PartyName;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class InvoiceMatcherTest extends TestCase
{
    #[DataProvider('citations')]
    public function test_recognises_invoice_numbers(string $text, string $number, bool $expected): void
    {
        $this->assertSame($expected, InvoiceCitation::isCitedIn($text, $number, 2026));
    }

    public static function citations(): array
    {
        return [
            'uguale' => ['Saldo fatt 135/A', '135/A', true],
            'attaccato' => ['FT135A', '135/A', true],
            'solo numero' => ['pagamento fattura 135', '135/A', true],
            'più numeri' => ['FATT 135 E 136', '135/A', true],
            'altra serie' => ['fatt 135/B', '135/A', false],
            'numero più lungo' => ['fatt 1351', '135', false],
            'zeri davanti' => ['fatt 0135', '135', true],
            'anno nel numero' => ['fatt 135', 'FPR 135/26', true],
            'anno davanti' => ['ft n.135', '2026/135', true],
            'anno da solo' => ['saldo 2026', '2026/135', false],
            'dentro una data' => ['bonifico del 12/11/2026', '12', false],
            'dentro un importo' => ['importo 135,00', '135', false],
            'dentro un codice' => ['CRO A135B77', '135', false],
            'senza cifre' => ['fattura UNICA', 'UNICA', false],
        ];
    }

    public function test_names_ignore_legal_form_accents_and_order(): void
    {
        $this->assertTrue(PartyName::appearsIn('Da SOCIETA PERO S.R.L.; saldo', 'Società Però Srl'));
        $this->assertTrue(PartyName::same('Rossi Mario', 'MARIO ROSSI'));
        $this->assertFalse(PartyName::same('Rossi Mario', 'Rossi Maria'));
        $this->assertFalse(PartyName::appearsIn('Da ALTRA SRL', 'S.r.l.'));
        // La banca taglia i nomi lunghi
        $this->assertTrue(PartyName::appearsIn('Da COSTRUZIONI GENERALI DELLA TUSC', 'Costruzioni Generali della Tuscia Meridionale'));
    }

    public function test_strong_proposal_covers_several_invoices(): void
    {
        $proposal = $this->propose('Da CLIENTE PROVA SRL; fatt 10 e 11', 30000, [$this->due(1, '10', 10000), $this->due(2, '11', 20000)]);

        $this->assertTrue($proposal->isStrong);
        $this->assertSame([1 => 10000, 2 => 20000], $proposal->dues);
    }

    public function test_strong_proposal_for_one_instalment(): void
    {
        $dues = [$this->due(1, '10', 10000, invoice: 5), $this->due(2, '10', 10000, invoice: 5), $this->due(3, '10', 15000, invoice: 5)];

        $this->assertSame([1 => 10000], $this->propose('Da CLIENTE PROVA; fatt 10', 10000, $dues)->dues);
        $this->assertSame([3 => 15000], $this->propose('Da CLIENTE PROVA; fatt 10', 15000, $dues)->dues);
        $this->assertCount(3, $this->propose('Da CLIENTE PROVA; fatt 10', 35000, $dues)->dues);
    }

    public function test_cited_number_of_another_client_is_not_strong(): void
    {
        $proposal = $this->propose('Da ALTRO CLIENTE; fatt 10', 10000, [$this->due(1, '10', 10000)]);

        $this->assertFalse($proposal->isStrong);
    }

    public function test_cited_invoices_with_a_different_total_are_not_proposed(): void
    {
        $this->assertNull($this->propose('Da CLIENTE PROVA; fatt 10', 5000, [$this->due(1, '10', 10000)]));
    }

    public function test_weak_proposal_needs_a_single_candidate(): void
    {
        $this->assertFalse($this->propose('Bonifico', 10000, [$this->due(1, '10', 10000)])->isStrong);
        $this->assertNull($this->propose('Bonifico', 10000, [$this->due(1, '10', 10000), $this->due(2, '11', 10000)]));

        // Il nome del cliente scioglie il dubbio
        $proposal = $this->propose('Da SECONDO SPA', 10000, [$this->due(1, '10', 10000), $this->due(2, '11', 10000, contact: 2, name: 'Secondo Spa')]);
        $this->assertSame([2 => 10000], $proposal->dues);
    }

    public function test_an_invoice_issued_after_the_movement_is_ignored(): void
    {
        $this->assertNull($this->propose('Bonifico', 10000, [$this->due(1, '10', 10000, issuedOn: '2026-06-02')]));
    }

    public function test_the_same_due_is_never_proposed_twice(): void
    {
        $proposals = InvoiceMatcher::propose([
            $this->movement(1, 'Bonifico generico', 10000),
            $this->movement(2, 'Da CLIENTE PROVA; fatt 10', 10000),
        ], [$this->due(1, '10', 10000)]);

        // Vince la proposta forte, anche se il suo movimento viene dopo
        $this->assertSame([2], array_keys($proposals));
    }

    private function propose(string $text, int $cents, array $dues): ?MatchProposal
    {
        return InvoiceMatcher::propose([$this->movement(1, $text, $cents)], $dues)[1] ?? null;
    }

    private function movement(int $id, string $text, int $cents): BankMovement
    {
        return new BankMovement($id, CarbonImmutable::parse('2026-06-01'), $cents, $text);
    }

    private function due(int $id, string $number, int $cents, ?int $invoice = null, int $contact = 1, string $name = 'Cliente Prova Srl', string $issuedOn = '2026-05-01'): OpenDue
    {
        return new OpenDue($id, $invoice ?? $id, $number, CarbonImmutable::parse($issuedOn), $cents, $contact, $name);
    }
}
