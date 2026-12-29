<?php

namespace Tests\Feature\Billing;

use App\Livewire\Billing\CompanyTab;
use App\Models\BankTransaction;
use App\Models\BillingContact;
use App\Models\BillingSetting;
use App\Models\ExpenseCategory;
use App\Models\Invoice;
use App\Support\Authorization\PermissionCatalog as P;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Tests\Feature\Treasury\BuildsTreasury;

class CompanyTabTest extends BillingTestCase
{
    use BuildsInvoices;
    use BuildsTreasury;

    public function test_company_data_are_saved_and_the_missing_ones_listed(): void
    {
        $tab = Livewire::actingAs($this->admin())->test(CompanyTab::class)
            ->set('form.name', 'Nostra Srl')->set('form.vat_number', '123')->set('form.tax_regime', 'RF19')->call('save')
            ->assertSee('Salvato, ma da completare:')
            ->assertSee('Dati azienda: partita IVA mancante o non valida')
            ->assertSee('Dati azienda: indirizzo incompleto (via, CAP, comune, sigla provincia)');

        $tab->set('form.vat_number', '12345678903')->set('form.address', 'Via Prova')->set('form.postal_code', '20100')->set('form.city', 'Milano')->set('form.province', 'mi')
            ->set('form.iban', 'IT60X0542811101000000123457')->call('save')->assertSee("L'IBAN non è valido: controlla le cifre.")
            ->set('form.iban', self::IBAN)->call('save')->assertSee('Dati azienda salvati.');

        $settings = BillingSetting::current();
        $this->assertSame(['Nostra Srl', '12345678903', 'MI', 'RF19', self::IBAN], [$settings->company_name, $settings->vat_number, $settings->province, $settings->tax_regime, $settings->iban]);
    }

    public function test_the_tab_needs_every_permission_it_uses(): void
    {
        Livewire::actingAs($this->userWith(P::FATTURE_ACCESS))->test(CompanyTab::class)->assertForbidden();

        BillingSetting::current()->update(['iban' => self::IBAN]);
        $tab = Livewire::actingAs($this->userWith(P::FATTURE_ACCESS, P::FATTURE_EDIT, P::FATTURE_IMPORT))->test(CompanyTab::class)
            ->assertOk()->assertDontSee('IBAN del conto')->assertSet('form.iban', '');
        $tab->set('form.iban', self::OTHER_IBAN)->set('form.name', 'Nostra')->call('save');
        $this->assertSame(self::IBAN, BillingSetting::current()->iban);
        $tab->call('restore')->assertForbidden();
    }

    /** Il cliente può ricaricare la copia salvata con il suo programma */
    public function test_the_copy_of_the_old_program_can_be_loaded(): void
    {
        $this->invoice(['number' => 'VECCHIA']);
        $categories = ExpenseCategory::count();
        $copy = json_encode([
            'formato' => 'newizard-fatturazione-1', 'del' => '2026-12-20T08:00:00.000Z',
            'dati' => [
                'az' => ['nome' => 'Azienda Copia Srl', 'piva' => '12345678903', 'regime' => 'RF01'],
                'rub' => [['id' => 1, 'nome' => 'Cliente Copia', 'ruolo' => 'Cliente']],
                'em' => [], 'ri' => [], 'bon' => [], 'bk' => ['mv' => [], 'st' => []],
            ],
        ]);

        $tab = Livewire::actingAs($this->admin())->test(CompanyTab::class)->set('copy', UploadedFile::fake()->createWithContent('copia.json', $copy));
        $this->assertNotNull($tab->get('found'), (string) $tab->get('notice'));
        $this->assertSame('VECCHIA', Invoice::sole()->number);

        $tab->call('restore')->assertSet('found', null)->assertSee('Copia ricaricata');
        $this->assertSame([0, 0, 'Cliente Copia', $categories], [Invoice::count(), BankTransaction::count(), BillingContact::sole()->name, ExpenseCategory::count()]);
        $this->assertSame('Azienda Copia Srl', BillingSetting::current()->company_name);
    }
}
