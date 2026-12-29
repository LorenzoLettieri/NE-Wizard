<?php

namespace Tests\Feature\Billing;

use App\Support\Authorization\PermissionCatalog as P;
use Illuminate\Support\Facades\File;

class BillingGuideTest extends BillingTestCase
{
    public function test_the_guide_shows_only_what_the_user_can_do(): void
    {
        $url = route('fatture.guida');
        $this->actingAs($this->userWith())->get($url)->assertForbidden();

        $reader = $this->actingAs($this->userWith(P::FATTURE_ACCESS))->get($url)->assertOk()->assertSee('Vedere chi deve ancora pagare')->getContent();
        $this->assertSame([], array_intersect($this->sections($reader), ['importa-fatture', 'registra-fattura', 'estratto-conto', 'previsione', 'prelievo', 'impostazioni', 'copia']));
        $this->assertStringNotContainsString('tesoreria', $reader);
        $this->assertStringNotContainsStringIgnoringCase('stipendi', $reader);

        $treasury = $this->actingAs($this->userWith(P::FATTURE_ACCESS, P::TESORERIA_ACCESS))->get($url)->getContent();
        $this->assertContains('previsione', $this->sections($treasury));
        $this->assertSame([], array_intersect($this->sections($treasury), ['estratto-conto', 'prelievo', 'copia']));

        $admin = $this->sections($this->actingAs($this->admin())->get($url)->getContent());
        $this->assertContains('prelievo', $admin);
        $this->assertContains('copia', $admin);
    }

    /** Il pulsante "?" di ogni pagina porta a un punto che esiste */
    public function test_help_links_point_to_existing_sections(): void
    {
        $sections = $this->sections($this->actingAs($this->admin())->get(route('fatture.guida'))->getContent());
        $topics = [];

        foreach (['reports', 'treasury', 'invoices', 'billing'] as $directory) {
            foreach (File::allFiles(resource_path("views/{$directory}")) as $file) {
                preg_match_all('/<x-billing\.help topic="([^"]+)"/', $file->getContents(), $matches);
                array_push($topics, ...$matches[1]);
            }
        }

        $this->assertNotEmpty($topics);
        $this->assertSame([], array_values(array_diff($topics, $sections)));
    }

    /** @return list<string> */
    private function sections(string $html): array
    {
        preg_match_all('/<section id="([^"]+)"/', $html, $matches);

        return $matches[1];
    }

    public function test_the_print_button_of_a_section_finds_it_by_class(): void
    {
        $this->blade('<x-billing.print-button section="billing-detail" />')->assertSee("closest('.billing-detail')");
        $this->blade('<x-billing.print-button />')->assertSee('billingPrint(null)', false);
    }
}
