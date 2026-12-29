@props([
    'label' => 'Stampa',
    'section' => null,
])

{{-- Stampa la pagina, o solo la sezione indicata. Dalla finestra di stampa si può salvare anche in PDF --}}
<button type="button" {{ $attributes->class('btn btn-sm btn-outline-secondary d-print-none') }} x-data
    x-on:click="window.billingPrint({{ $section === null ? 'null' : '$el.closest('.\Illuminate\Support\Js::from('.'.$section).')' }})">
    <i class="bi bi-printer" aria-hidden="true"></i> {{ $label }}
</button>
