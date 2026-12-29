@props(['tab'])

{{-- Cornice comune delle schede della Fatturazione --}}
<x-layout>
    <x-billing.navbar :tab="$tab" />
    <div class="fatt">
        @include('billing.styles')
        <h1 class="visually-hidden">Fatturazione: {{ $tab->label() }}</h1>
        <main>
            {{ $slot }}
        </main>
        @include('billing.manual', ['tab' => $tab])
        <div id="tip" role="tooltip" hidden></div>
        @include('billing.print')
        <script>
            // Dati di x-billing.search
            window.billingSearch = () => ({
                search: '',
                found(row) {
                    return row.dataset.search.includes(this.search.trim().toLowerCase());
                },
                isEmpty() {
                    return this.search.trim() !== '' && ! [...this.$root.querySelectorAll('[data-search]')].some((row) => this.found(row));
                },
            });
        </script>
        <script>
            (() => {
                const tip = document.getElementById('tip');
                const hide = () => { tip.hidden = true; };

                // Spiegazione al passaggio del mouse, al tocco o con la tastiera sugli elementi con data-tip
                const show = (event) => {
                    const target = event.target.closest?.('[data-tip]');

                    if (!target) {
                        hide();
                        return;
                    }

                    tip.textContent = target.dataset.tip;
                    tip.hidden = false;

                    const box = target.getBoundingClientRect();
                    const isFocus = event.type === 'focusin';
                    const x = isFocus ? box.left + box.width / 2 : event.clientX;
                    const y = isFocus ? box.top : event.clientY;
                    const above = y - tip.offsetHeight - 12;
                    tip.style.left = `${Math.max(8, Math.min(x + 14, innerWidth - tip.offsetWidth - 8))}px`;
                    tip.style.top = `${above > 4 ? above : y + 18}px`;
                };

                ['pointermove', 'pointerdown', 'focusin'].forEach((name) => document.addEventListener(name, show));
                document.addEventListener('focusout', hide);
                document.addEventListener('scroll', hide, true);

                // Un file lasciato cadere fuori posto non deve far uscire dalla pagina
                ['dragover', 'drop'].forEach((name) => document.addEventListener(name, (event) => event.preventDefault()));
            })();
        </script>
    </div>
</x-layout>
