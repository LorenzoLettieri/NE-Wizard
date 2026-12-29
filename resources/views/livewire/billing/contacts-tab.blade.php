@php
    use App\Models\BillingContact;
    use App\Support\Billing\Iban;

    // In tabella il cliente legge "Entrambi" e "Altro", nella finestra la descrizione completa
    $shortRoles = ['entrambi' => 'Entrambi', 'altro' => 'Altro'] + BillingContact::ROLES;
@endphp
<div x-data="billingSearch()">
    <x-billing.notice :text="$notice" :is-error="$noticeIsError" />

    <div class="inline" style="margin-bottom: 12px">
        @if ($canEdit)
            <button type="button" class="primary" wire:click="edit">Aggiungi contatto</button>
        @endif
        <span class="muted">Clienti: {{ $clientCount }}, fornitori: {{ $supplierCount }}</span>
    </div>
    <x-billing.search label="Cerca nome o partita IVA" />
    <table class="stack">
        <thead>
            <tr><th>Nome</th><th>Ruolo</th><th>P.IVA</th><th>Telefono</th><th>Indirizzo</th><th>Codice SdI o PEC</th>@if ($canSeeIban)<th>IBAN</th>@endif<th></th></tr>
        </thead>
        <tbody>
            @foreach ($contacts as $contact)
                @php
                    $street = implode(' ', array_filter([$contact->address, $contact->street_number]));
                    $city = implode(' ', array_filter([$contact->postal_code, $contact->city, $contact->province ? "({$contact->province})" : null]));
                @endphp
                <tr wire:key="contact-{{ $contact->id }}" data-search="{{ mb_strtolower("{$contact->name} {$contact->vat_number} {$contact->tax_code}") }}" x-show="found($el)">
                    <td data-label="Nome">{{ $contact->name }}@if ($contact->company)<div class="muted">In NEwizard: {{ $contact->company->name }}</div>@endif @if ($contact->notes)<div class="muted">{{ $contact->notes }}</div>@endif</td>
                    <td data-label="Ruolo">{{ $shortRoles[$contact->role] ?? $contact->role }}</td>
                    <td data-label="P.IVA">{{ $contact->vat_number ?: $contact->tax_code }}</td>
                    <td data-label="Telefono">{{ $contact->phone }}</td>
                    <td data-label="Indirizzo">{{ implode(', ', array_filter([$street, $city])) }}</td>
                    <td data-label="SdI o PEC">{{ $contact->sdi_code ?: ($contact->pec ?: ($contact->role === 'altro' ? '' : 'da completare')) }}</td>
                    @if ($canSeeIban)<td data-label="IBAN">{{ Iban::format($contact->iban) }}</td>@endif
                    <td data-label="Azioni">@if ($canEdit)<button type="button" wire:click="edit({{ $contact->id }})">Modifica</button>@endif</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    @if ($editingId !== null)
        <x-billing.dialog close="close()" wire:key="contact-form">
            <h2>{{ $editingId ? 'Modifica contatto' : 'Nuovo contatto' }}</h2>
            <form wire:submit="save">
                <x-billing.identity-fields>
                    <label class="span-2">Telefono<input type="tel" wire:model="form.phone" maxlength="25"></label>
                    <label class="span-2">Codice destinatario<input wire:model="form.sdi_code" maxlength="7"></label>
                    <label class="span-2">PEC<input type="email" wire:model="form.pec"></label>
                    @if ($canSeeIban)
                        <label class="span-2">IBAN<input wire:model="form.iban" maxlength="42" @disabled(! $canEditIban)></label>
                    @endif
                    <label class="span-2">Impresa in NEwizard<select wire:model="form.company_id">
                        <option value=""></option>
                        @foreach ($companies as $id => $name)
                            <option value="{{ $id }}">{{ $name }}</option>
                        @endforeach
                    </select></label>
                    <label class="span-2">Note<input wire:model="form.notes" maxlength="120"></label>
                    <label class="span-2">Ruolo<select wire:model="form.role">
                        @foreach (BillingContact::ROLES as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select></label>
                </x-billing.identity-fields>
                <p class="negative" role="alert">{{ $formError }}</p>
                <div class="inline">
                    <button class="primary" wire:loading.attr="disabled" wire:target="save">Salva</button>
                    <button type="button" wire:click="close">Annulla</button>
                </div>
            </form>
        </x-billing.dialog>
    @endif
</div>
