<?php

namespace Tests\Feature\Billing;

use App\Livewire\Billing\ContactsTab;
use App\Models\BillingContact;
use App\Models\Company;
use App\Support\Authorization\PermissionCatalog as P;
use Livewire\Livewire;
use Tests\Feature\Treasury\BuildsTreasury;

class ContactsTabTest extends BillingTestCase
{
    use BuildsInvoices;
    use BuildsTreasury;

    private const EDITOR = [P::FATTURE_ACCESS, P::FATTURE_EDIT];

    public function test_a_contact_is_created_and_edited(): void
    {
        $company = Company::create(['name' => 'Impresa Uno']);
        $tab = Livewire::actingAs($this->admin())->test(ContactsTab::class)->call('edit')->assertSet('form.role', 'cliente')
            ->call('save')->assertSet('formError', 'Scrivi la denominazione.')
            ->set('form.name', 'Alfa Srl')->set('form.vat_number', 'IT 12345678903')->set('form.province', 'mi')
            ->set('form.role', 'fornitore')->set('form.company_id', (string) $company->id)
            ->call('save')->assertSet('formError', null)->assertSet('editingId', null)->assertSee('Contatto salvato.');

        $contact = BillingContact::sole();
        $this->assertSame(['12345678903', 'MI', 'fornitore'], [$contact->vat_number, $contact->province, $contact->role]);
        $this->assertTrue($contact->company->is($company));

        $tab->call('edit', $contact->id)->assertSet('form.name', 'Alfa Srl')->set('form.name', 'Alfa Spa')->call('save')->assertSee('Alfa Spa');
        $this->assertSame('Alfa Spa', BillingContact::sole()->name);
    }

    public static function mistakes(): array
    {
        return [
            'partita IVA' => [['vat_number' => '12345678901'], 'La partita IVA non è valida: controlla le 11 cifre.'],
            'già presente' => [['vat_number' => '12345678903'], 'Questa partita IVA è già in rubrica.'],
            'codice destinatario' => [['sdi_code' => 'AB'], 'Il codice destinatario ha 7 caratteri.'],
            'PEC' => [['pec' => 'non-valida'], 'La PEC non è valida.'],
            'IBAN' => [['iban' => 'IT60X0542811101000000123457'], "L'IBAN non è valido: controlla le cifre."],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('mistakes')]
    public function test_mistakes_are_explained(array $values, string $message): void
    {
        $this->contact('Beta Srl', ['vat_number' => '12345678903']);
        $tab = Livewire::actingAs($this->admin())->test(ContactsTab::class)->call('edit')->set('form.name', 'Gamma');

        foreach ($values as $field => $value) {
            $tab->set("form.{$field}", $value);
        }

        $tab->call('save')->assertSet('formError', $message);
        $this->assertSame(1, BillingContact::count());
    }

    /** Le partite IVA estere arrivano dalle fatture: un contatto così deve restare modificabile */
    public function test_a_foreign_vat_number_already_saved_is_kept(): void
    {
        $contact = $this->contact('Gamma GmbH', ['vat_number' => 'DE123456789', 'country' => 'DE']);

        Livewire::actingAs($this->admin())->test(ContactsTab::class)->call('edit', $contact->id)->set('form.city', 'Berlin')->call('save')->assertSet('formError', null);

        $this->assertSame(['DE123456789', 'Berlin'], [$contact->refresh()->vat_number, $contact->city]);
    }

    public function test_only_treasury_editors_see_and_change_an_iban(): void
    {
        $contact = $this->contact('Fornitore', ['iban' => self::IBAN]);

        $tab = Livewire::actingAs($this->userWith(...self::EDITOR))->test(ContactsTab::class)->assertDontSee('IBAN')->call('edit', $contact->id)
            ->assertSet('form.iban', '')->assertDontSee('IBAN');
        $this->assertStringNotContainsString('0542811101000000123456', json_encode($tab->snapshot));
        $tab->set('form.iban', self::OTHER_IBAN)->set('form.city', 'Roma')->call('save')->assertSet('formError', null);
        $this->assertSame([self::IBAN, 'Roma'], [$contact->refresh()->iban, $contact->city]);

        Livewire::actingAs($this->userWith(P::TESORERIA_ACCESS, ...self::EDITOR))->test(ContactsTab::class)->assertSee('IT60 X054 2811 1010 0000 0123 456')
            ->call('edit', $contact->id)->set('form.iban', self::OTHER_IBAN)->call('save');
        $this->assertSame(self::IBAN, $contact->refresh()->iban);

        Livewire::actingAs($this->userWith(P::TESORERIA_ACCESS, P::TESORERIA_EDIT, ...self::EDITOR))->test(ContactsTab::class)
            ->call('edit', $contact->id)->set('form.iban', 'it51 x030 0203 2800 0040 0162 854')->call('save')->assertSet('formError', null);
        $this->assertSame(self::OTHER_IBAN, $contact->refresh()->iban);
    }

    public function test_readers_cannot_change_contacts(): void
    {
        $contact = $this->contact();
        $tab = fn () => Livewire::actingAs($this->userWith(P::FATTURE_ACCESS))->test(ContactsTab::class);

        $tab()->assertSee('Cliente Prova Srl')->assertDontSee('Modifica')->call('edit', $contact->id)->assertForbidden();
        $tab()->call('edit')->assertForbidden();
        Livewire::actingAs($this->userWith())->test(ContactsTab::class)->assertForbidden();
    }
}
