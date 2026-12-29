@props(['tab' => null])

{{--
    Seconda barra, subito sotto quella di NEwizard: compare solo nelle pagine della Fatturazione.
    Sugli schermi stretti si chiude in un pulsante con il nome della scheda aperta.
--}}
<nav class="navbar navbar-expand-lg bg-body-tertiary border-bottom billing-nav" aria-label="Schede della Fatturazione">
    <div class="container-fluid mx-lg-5">
        <button class="navbar-toggler billing-nav-toggle" type="button" data-bs-toggle="collapse" data-bs-target="#billingNav"
            aria-controls="billingNav" aria-expanded="false">
            {{ $tab?->label() ?? 'Schede' }} <i class="bi bi-chevron-down" aria-hidden="true"></i>
        </button>
        @if ($tab)
            <button type="button" class="btn btn-primary billing-nav-help order-lg-last" data-manual="open" aria-label="Apri il manuale" title="Manuale">?</button>
        @endif
        <div class="collapse navbar-collapse" id="billingNav">
            <ul class="navbar-nav flex-lg-wrap">
                @foreach (\App\Support\Billing\BillingTab::openTo(auth()->user()) as $item)
                    <li class="nav-item">
                        <a @class(['nav-link', 'active' => $item === $tab]) href="{{ $item->url() }}" @if ($item === $tab) aria-current="page" @endif>{{ $item->label() }}</a>
                    </li>
                @endforeach
            </ul>
        </div>
    </div>
</nav>
<style>
.billing-nav { --bs-navbar-padding-y: 0; --bs-navbar-nav-link-padding-x: .5rem }
.billing-nav .nav-link { border-bottom: 3px solid transparent; padding-block: .65rem calc(.65rem - 3px); white-space: nowrap }
.billing-nav .nav-link:hover { border-color: var(--bs-border-color) }
.billing-nav .nav-link.active { border-color: var(--bs-primary); font-weight: 600 }
.billing-nav-help { width: 36px; height: 36px; padding: 0; border-radius: 50%; font-weight: 700; flex: none; align-self: flex-start; margin-top: 4px }
.billing-nav-toggle { border: 0; padding: .75rem 0; font-size: 1rem; font-weight: 600; color: var(--bs-emphasis-color) }
.billing-nav-toggle .bi { display: inline-block; font-size: .8em; transition: transform .2s }
.billing-nav-toggle[aria-expanded=true] .bi { transform: rotate(180deg) }
@media (max-width: 991.98px) {
    .billing-nav .navbar-nav { padding-bottom: .5rem }
    .billing-nav .nav-link { border-bottom: 0; border-left: 3px solid transparent; padding: .6rem .8rem }
}
</style>
