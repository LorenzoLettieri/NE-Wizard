@props(['config', 'label'])

{{-- La chiave cambia con i dati: Livewire ricrea il grafico invece di toccare quello disegnato da ApexCharts --}}
<div wire:key="chart-{{ md5(json_encode($config)) }}">
    <div wire:ignore x-data="billingChart(@js($config))" role="img" aria-label="{{ $label }}">
        {{-- La larghezza viene solo dalla pagina: senza, un grafico già disegnato la terrebbe larga quando la finestra si stringe --}}
        <div x-ref="canvas" class="billing-chart" style="contain: inline-size"></div>
    </div>
</div>
