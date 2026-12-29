{{--
    Stampa della Fatturazione. window.billingPrint('id') stampa solo il foglio con quell'id (x-billing.sheet);
    dalla finestra di stampa si può salvare anche in PDF.
--}}
<style>
.fatt .sheet { display: none }
@media print {
    @page { size: A4; margin: 14mm 14mm 18mm; @bottom-right { content: 'Pagina ' counter(page) ' di ' counter(pages); font: 9pt "Segoe UI", sans-serif } }
    nav.navbar, #app-toasts, .print-hidden, .fatt button, .fatt #tip { display: none !important }
    .fatt > main { max-width: none; padding: 0 }
    .fatt .bar, .fatt .column, .fatt .link { display: revert !important }
    .fatt .bar { display: grid !important }
    .fatt .column { display: flex !important }
    .fatt .scroll, .fatt .columns { overflow: visible }
    .fatt tr, .fatt .tiles { break-inside: avoid }
    .fatt * { print-color-adjust: exact }
    body.printing-sheet > *:not(.fatt), body.printing-sheet > .fatt > *:not(.sheet):not(style) { display: none !important }
    body.printing-sheet .fatt { min-height: 0 }
    body.printing-sheet .fatt > .sheet { display: block; font-size: 10pt }
    .fatt .sheet h2 { font-size: 16pt; margin: 0 0 6px }
    .fatt .sheet p { margin: 0 0 14px }
    .fatt .sheet th, .fatt .sheet td { border: 1px solid #bebebe; padding: 5px 6px }
    .fatt .sheet th { background: var(--blue); color: #fff; font-size: 10pt }
    .fatt .sheet tfoot { display: table-row-group; font-weight: 600 }
    .fatt .sheet tfoot td { background: #ebebeb }
    .fatt .sheet td.text { overflow-wrap: anywhere }
}
</style>
<script>
    (() => {
        const root = document.documentElement;
        let restoreTheme = null;

        // Vale anche per Ctrl+P: con il tema scuro uscirebbe testo bianco su carta bianca
        const useLightTheme = () => {
            if (restoreTheme) {
                return;
            }

            const theme = root.getAttribute('data-bs-theme');
            root.setAttribute('data-bs-theme', 'light');
            restoreTheme = () => {
                root.setAttribute('data-bs-theme', theme);
                restoreTheme = null;
            };
        };

        window.addEventListener('beforeprint', useLightTheme);
        window.addEventListener('afterprint', () => restoreTheme?.());

        window.billingPrint = (id) => {
            // Il foglio può stare dentro una finestra o in fondo alla scheda: in stampa serve in cima, da solo
            const sheet = document.getElementById(id).cloneNode(true);
            sheet.removeAttribute('id');
            document.querySelector('.fatt').append(sheet);
            document.body.classList.add('printing-sheet');

            window.addEventListener('afterprint', () => {
                sheet.remove();
                document.body.classList.remove('printing-sheet');
            }, { once: true });

            useLightTheme();
            window.print();
        };
    })();
</script>
