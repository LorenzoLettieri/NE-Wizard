@props(['topic'])

{{-- Apre la guida sul punto che spiega la pagina --}}
<a {{ $attributes->class('btn btn-sm btn-outline-secondary rounded-circle d-print-none align-middle') }} href="{{ route('fatture.guida') }}#{{ $topic }}" title="Come si usa" aria-label="Come si usa questa pagina"><i class="bi bi-question-lg" aria-hidden="true"></i></a>
