@props([
    'id',
    'heading',
    // Parole che chi cerca potrebbe usare e che nel testo non ci sono
    'keywords' => '',
])

<section id="{{ $id }}" class="card border-0 shadow-sm mb-3 billing-guide-section" data-keywords="{{ $keywords }}" tabindex="-1" style="scroll-margin-top: 1rem">
    <div class="card-body p-4">
        <h2 class="h5">{{ $heading }}</h2>
        {{ $slot }}
    </div>
</section>
