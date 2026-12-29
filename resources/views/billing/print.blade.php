{{-- Stampa delle pagine della Fatturazione: tema chiaro, niente menu, filtri e pulsanti, azienda e data in testa --}}
@php
    $companyName = \App\Models\BillingSetting::query()->orderBy('id')->value('company_name');
@endphp
<div id="billing-print-header" class="d-none d-print-block mb-3">
    @if ($companyName) <strong>{{ $companyName }}</strong><br> @endif
    <span class="small">Stampato il {{ \App\Support\Billing\BillingClock::today()->format('d/m/Y') }}. Dati di gestione, non sostituiscono la contabilità ufficiale.</span>
</div>
<style>
    @media print {
        @page { size: A4; margin: 14mm 12mm 16mm; @bottom-right { content: 'Pagina ' counter(page) ' di ' counter(pages); font-size: 9pt; } }
        nav.navbar, #app-toasts, .table-sticky-head-overlay, .print-hidden, main .btn, .card .btn:not(.btn-link), .nav-pills, .form-select, .form-control, .form-label { display: none !important; }
        .card { border: 0 !important; box-shadow: none !important; break-inside: auto; }
        .card-body { padding: .25rem 0 !important; }
        .billing-chart, .billing-chart .apexcharts-canvas, .billing-chart svg.apexcharts-svg { width: 100% !important; height: auto !important; min-height: 0 !important; }
        .overflow-auto { overflow: visible !important; }
        .container, .container-fluid { max-width: none !important; width: 100% !important; padding: 0 !important; }
        table { font-size: 9pt; }
        tr, .alert, .print-keep { break-inside: avoid; }
        {{-- I browser non stampano gli sfondi: il testo chiaro delle etichette sparirebbe --}}
        .badge { padding: 0 .5rem 0 0 !important; color: inherit !important; }
        :focus { outline: 0 !important; box-shadow: none !important; }
        .btn-link { padding: 0 !important; color: inherit !important; font-size: inherit !important; text-decoration: none !important; }
        thead { display: table-header-group; }
        h1 { font-size: 16pt; }
        a { color: inherit !important; text-decoration: none !important; }
    }
</style>
<script>
    (() => {
        const root = document.documentElement;
        let restore = null;

        // Lo script sta in fondo alla pagina, l'intestazione deve uscire in cima al foglio
        document.querySelector('nav.navbar')?.after(document.getElementById('billing-print-header'));

        const prepare = () => {
            if (restore) {
                return;
            }

            const theme = root.getAttribute('data-bs-theme');
            root.setAttribute('data-bs-theme', 'light');
            restore = () => {
                root.setAttribute('data-bs-theme', theme);
                restore = null;
            };
        };

        // Vale anche per Ctrl+P: con il tema scuro uscirebbe testo bianco su carta bianca
        window.addEventListener('beforeprint', prepare);
        window.addEventListener('afterprint', () => restore?.());

        window.billingPrint = (section = null) => {
            prepare();
            const header = document.getElementById('billing-print-header');
            const home = document.createComment('intestazione di stampa');
            const hidden = [];

            if (section) {
                for (let node = section; node && node !== document.body; node = node.parentElement) {
                    [...node.parentElement.children].filter((other) => other !== node && !other.classList.contains('print-hidden')).forEach((other) => {
                        other.classList.add('print-hidden');
                        hidden.push(other);
                    });
                }

                header.before(home);
                section.prepend(header);
                header.classList.remove('print-hidden');
            }

            window.addEventListener('afterprint', () => {
                hidden.forEach((node) => node.classList.remove('print-hidden'));

                if (home.parentNode) {
                    home.replaceWith(header);
                }
            }, { once: true });

            // I grafici si ridisegnano al cambio di tema: serve un attimo prima di aprire la finestra
            setTimeout(() => window.print(), 400);
        };
    })();
</script>
