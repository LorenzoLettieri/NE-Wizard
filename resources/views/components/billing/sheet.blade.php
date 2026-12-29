@props(['id', 'title'])

{{-- Foglio da stampare: a schermo non si vede --}}
<div class="sheet" id="{{ $id }}">
    <h2>{{ $title }}</h2>
    <p>{{ collect([\App\Models\BillingSetting::current()->company_name])->filter()->map(fn ($name) => rtrim($name, '.').'.')->implode('') }}
        Stampato il {{ \App\Support\Billing\Wording::date(\App\Support\Billing\BillingClock::today()) }}. Importi in euro.</p>
    {{ $slot }}
</div>
