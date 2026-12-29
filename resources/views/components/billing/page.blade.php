@props(['tab'])

{{-- Cornice comune delle schede della Fatturazione --}}
<x-layout>
    <div class="fatt">
        @include('billing.styles')
        <header class="print-hidden">
            <div>
                <div class="inline" style="gap: 18px">
                    <img class="logo" src="/images/logo.png" alt="NE Service">
                    <div>
                        <h1>Fatturazione</h1>
                        <div class="muted">Nessun invio reale all'Agenzia delle Entrate.</div>
                    </div>
                    <button type="button" class="primary" data-manual="open" aria-label="Apri il manuale" title="Manuale"
                        style="margin-left: auto; width: 48px; height: 48px; border-radius: 50%; padding: 0; font-size: 24px; font-weight: 700">?</button>
                </div>
                <nav class="tabs" aria-label="Schede della Fatturazione">
                    @foreach (\App\Support\Billing\BillingTab::openTo(auth()->user()) as $item)
                        <a href="{{ $item->url() }}" @if ($item === $tab) aria-current="page" @endif>{{ $item->label() }}</a>
                    @endforeach
                </nav>
            </div>
        </header>
        <main>
            {{ $slot }}
        </main>
        @include('billing.manual', ['tab' => $tab])
        <div id="tip" role="tooltip" hidden></div>
        @include('billing.print')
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
