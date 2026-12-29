@props(['close'])

{{-- Finestra sopra la pagina: esiste solo mentre serve, si chiude anche con Esc --}}
<dialog wire:ignore.self x-data x-init="$el.showModal()" x-on:cancel.prevent="$wire.{{ $close }}" {{ $attributes }}>
    {{ $slot }}
</dialog>
