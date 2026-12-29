@props([
    'title',
    'id',
    'close' => 'close',
    'note' => null,
])

{{-- Dettaglio aperto da un clic: porta a sé la pagina e il focus, e si può stampare da solo --}}
<div class="card border-primary shadow-sm mb-4 billing-detail" wire:key="detail-{{ $id }}" x-data
    x-init="$nextTick(() => { $el.scrollIntoView({ block: 'start' }); $refs.title.focus({ preventScroll: true }); })">
    <div class="card-body">
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
            <div>
                <h2 class="h5 mb-1" tabindex="-1" x-ref="title">{{ $title }}</h2>
                @if ($note) <p class="small text-body-secondary mb-0">{{ $note }}</p> @endif
            </div>
            <div class="d-flex gap-2">
                <x-billing.print-button section="billing-detail" />
                <button type="button" class="btn btn-sm btn-outline-secondary d-print-none" wire:click="{{ $close }}">Chiudi</button>
            </div>
        </div>
        <div class="overflow-auto">{{ $slot }}</div>
    </div>
</div>
