<?php

namespace Tests\Feature\Treasury;

use App\Livewire\PartyAnalysis;
use App\Models\ExpenseCategory;
use App\Models\Invoice;
use App\Models\Media;
use App\Services\Treasury\PartyMovements;
use App\Services\Treasury\TransactionMatching;
use App\Support\Authorization\PermissionCatalog as P;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Billing\BillingTestCase;
use Tests\Feature\Billing\BuildsInvoices;

/** Oggi è il 28/12/2026 */
class PartyAnalysisTest extends BillingTestCase
{
    use BuildsInvoices;
    use BuildsTreasury;

    public function test_received_transfers_get_the_name_of_the_client(): void
    {
        $this->contact('Rossi Srl', ['role' => 'cliente']);
        $this->contact('Rossi Impianti Srl', ['role' => 'cliente']);
        $this->contact('Fornitore Prova', ['role' => 'fornitore']);
        $invoice = $this->invoice(['issuedOn' => CarbonImmutable::parse('2026-11-01')]);
        $matched = $this->transaction(100000, '2026-12-01', 'Da NOME DIVERSO; SALDO');
        app(TransactionMatching::class)->match($matched, [$invoice->dues->sole()->id => 100000]);
        $this->transaction(100, '2026-12-02', 'Da ROSSI IMPIANTI S.R.L.; FT 9/A DEL 22/11/2026');
        $this->transaction(200, '2026-12-03', 'Da SCONOSCIUTO SPA; ACCONTO');
        $this->transaction(300, '2026-12-04', 'ACCREDITO FORNITORE PROVA');
        $this->transaction(400, '2026-12-05', attributes: ['is_internal_transfer' => true]);

        $movements = app(PartyMovements::class)->received();

        $this->assertSame(['Cliente Prova Srl', 'Rossi Impianti Srl', 'SCONOSCIUTO SPA', 'Altri accrediti'], $movements->pluck('name')->all());
        $this->assertSame([[30], [10], [], []], $movements->pluck('days')->all());
        $this->assertCount(1, app(PartyMovements::class)->received(CarbonImmutable::parse('2026-12-02'), CarbonImmutable::parse('2026-12-02')));
    }

    public function test_sent_transfers_separate_paid_pending_and_unverified(): void
    {
        $wages = ExpenseCategory::query()->where('is_fixed_cost', true)->firstOrFail();
        $this->contact('Officina Prova', ['role' => 'fornitore']);
        $paid = $this->transaction(-5000, '2026-12-10', 'VS DISP. TELEMATICHE DIFTT MARIO ROSSI');
        app(TransactionMatching::class)->linkTransfer($this->transfer(5000), $paid);
        $received = $this->invoice(['number' => 'R1', 'direction' => Invoice::RECEIVED, 'contactId' => $this->contact('Fornitore Srl')->id, 'issuedOn' => CarbonImmutable::parse('2026-11-11')]);
        app(TransactionMatching::class)->match($this->transaction(-100000, '2026-12-11', 'VS DISP'), [$received->dues->sole()->id => 100000]);
        $this->transaction(-600, '2026-12-12', 'PAGAMENTO POS OFFICINA PROVA');
        $this->transaction(-700, '2026-12-13', 'VS DISP. TELEMATICHE DIFTT STUDIO TECNICO BLU ACCONTO');
        $this->transaction(-800, '2026-12-14', 'VS DISP STIPENDI', attributes: ['expense_category_id' => $wages->id]);
        $this->transaction(-900, '2026-12-15', 'F24 TELEMATICO');
        $this->transfer(1000, '2026-12-20', ['beneficiary_name' => 'In Attesa']);
        $this->transfer(1100, '2026-11-20', ['beneficiary_name' => 'Vecchio']);

        $movements = app(PartyMovements::class)->sent()->keyBy('name');

        $this->assertEqualsCanonicalizing(['Mario Rossi', 'Fornitore Srl', 'Officina Prova', 'STUDIO TECNICO BLU', 'In Attesa', 'Vecchio'], $movements->keys()->all());
        $this->assertSame([30], $movements['Fornitore Srl']->days);
        $this->assertSame([true, false], [$movements['In Attesa']->isPending, $movements['Vecchio']->isPending]);
        $this->assertSame([false, true], [$movements['In Attesa']->isUnverified, $movements['Vecchio']->isUnverified]);
    }

    public function test_the_page_shows_names_details_and_receipts(): void
    {
        Storage::fake(Media::PRIVATE_DISK);
        $transfer = $this->transfer(5000, attributes: ['description' => 'Acconto cantiere']);
        $media = $transfer->media()->create(['file_path' => 'bank_transfers_media/r.pdf', 'file_name' => 'r.pdf', 'mime_type' => 'application/pdf', 'size' => 1]);
        $this->transaction(12345, '2026-12-01', 'Da ROSSI SPA; SALDO CANTIERE NORD');
        app(TransactionMatching::class)->linkTransfer($transfer, $this->transaction(-5000, '2026-12-10', 'VS DISP'));

        Livewire::actingAs($this->userWith(P::FATTURE_ACCESS, P::TESORERIA_ACCESS))->test(PartyAnalysis::class)
            ->assertSee('ROSSI SPA')->assertSee("123,45\u{00A0}€")->assertDontSee('SALDO CANTIERE NORD')
            ->call('show', 'ROSSI SPA')->assertSee('SALDO CANTIERE NORD')
            ->set('search', 'verdi')->assertSee('Nessun nome corrisponde')
            ->set('view', 'fornitori')->assertSet('detail', '')->assertSet('search', '')->assertSee('Mario Rossi')
            ->call('show', 'Mario Rossi')->assertSee('Acconto cantiere')->assertSee(route('media.download', $media))
            ->call('close')->assertDontSee('Acconto cantiere')
            ->set('view', 'spese')->assertSee('Senza categoria')->call('show', 'Senza categoria')->assertSee('VS DISP');
    }

    public function test_the_period_can_be_chosen(): void
    {
        $this->transaction(100, '2025-06-01', 'Da ANNO SCORSO; X');
        $statement = $this->statement(attributes: ['period_from' => '2026-12-01', 'period_to' => '2026-12-31']);
        $this->transaction(200, '2026-12-05', 'Da ULTIMO; X', $statement);
        $this->transaction(300, '2026-03-05', 'Da MARZO; X');
        $page = Livewire::actingAs($this->admin())->test(PartyAnalysis::class);

        $page->assertSee('ANNO SCORSO')->assertSee('ULTIMO')->assertSee('MARZO');
        $page->set('period', 'anno')->assertDontSee('ANNO SCORSO')->assertSee('MARZO');
        $page->set('period', 'scorso')->assertSee('ANNO SCORSO')->assertDontSee('MARZO');
        $page->set('period', 'ultimo')->assertSee('ULTIMO')->assertDontSee('MARZO');
        $page->set('period', 'date')->set('from', '2026-03-01')->set('to', '2026-03-31')->assertSee('MARZO')->assertDontSee('ULTIMO');
        $page->set('from', 'non-una-data')->set('to', '2026-02-31')->assertOk()->set('period', 'inventato')->set('view', 'inventata')->assertOk();
    }

    public function test_it_works_without_data(): void
    {
        foreach (array_keys(PartyAnalysis::VIEWS) as $view) {
            Livewire::actingAs($this->admin())->test(PartyAnalysis::class, ['view' => $view])->assertSee('Nessun movimento in questo periodo');
        }
    }
}
