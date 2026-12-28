@props(['config', 'label'])

{{-- La chiave cambia con i dati: Livewire ricrea il grafico invece di toccare quello disegnato da ApexCharts --}}
<div wire:key="chart-{{ md5(json_encode($config)) }}">
    <div wire:ignore x-data="billingChart(@js($config))" role="img" aria-label="{{ $label }}">
        <div x-ref="canvas"></div>
    </div>
</div>
