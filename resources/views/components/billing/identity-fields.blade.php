@props(['disabled' => false])

{{-- Campi comuni a "Dati azienda" e ai contatti della rubrica. Lo slot aggiunge quelli propri --}}
<div class="fields">
    <label class="span-all">Denominazione<input wire:model="form.name" maxlength="80" required @disabled($disabled)></label>
    <label class="span-2">Partita IVA<input wire:model="form.vat_number" inputmode="numeric" maxlength="11" @disabled($disabled)></label>
    <label class="span-2">Codice fiscale<input wire:model="form.tax_code" maxlength="16" @disabled($disabled)></label>
    <label class="span-2">Via o piazza<input wire:model="form.address" maxlength="60" @disabled($disabled)></label>
    <label>Civico<input wire:model="form.street_number" maxlength="8" @disabled($disabled)></label>
    <label>CAP<input wire:model="form.postal_code" inputmode="numeric" maxlength="5" @disabled($disabled)></label>
    <label class="span-2">Comune<input wire:model="form.city" maxlength="60" @disabled($disabled)></label>
    <label>Provincia<input wire:model="form.province" maxlength="2" @disabled($disabled)></label>
    {{ $slot }}
</div>
