@props(['text' => null, 'isError' => false])

{{-- Riquadro dei messaggi in cima alla scheda --}}
<div role="status">
    @if ($text !== null && $text !== '')
        <div class="notice {{ $isError ? 'bad' : 'ok' }}" wire:key="notice-{{ md5($text) }}" x-data x-init="$el.scrollIntoView({ block: 'nearest' })">{{ $text }}</div>
    @endif
</div>
