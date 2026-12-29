{{-- Manuale di istruzioni con la ricerca, aperto dal pulsante «?» --}}
<dialog id="manuale" aria-label="Manuale di istruzioni" data-help="{{ $tab->helpId() }}">
    <div class="manual-head">
        <div class="inline between" style="margin-bottom: 10px">
            <h2 style="margin: 0">Manuale di istruzioni</h2>
            <button type="button" data-manual="close">Chiudi</button>
        </div>
        <label>Cerca nel manuale<input type="search" autocomplete="off" placeholder="Per esempio: bonifico, scadenza, stipendi"></label>
        <div class="inline" style="margin-top: 10px">
            <button type="button" data-manual="tab">Aiuto su «{{ $tab->label() }}»</button>
            <button type="button" data-manual="index">Indice</button>
        </div>
    </div>
    <div class="manual-results" role="region" aria-live="polite" aria-label="Risultati" hidden></div>
    <div class="manual-text" tabindex="0">
        <div class="manual-index"></div>
        @include('billing.manual-text')
    </div>
</dialog>
<script>
    (() => {
        const dialog = document.getElementById('manuale');
        const search = dialog.querySelector('input');
        const results = dialog.querySelector('.manual-results');
        const text = dialog.querySelector('.manual-text');
        const index = dialog.querySelector('.manual-index');

        // Parole che non dicono nulla sull'argomento cercato
        const COMMON = new Set(('il lo la i gli le un uno una di a da in con su per tra fra e o ma che chi cui come dove quando '
            + 'quanto quanti quale quali cosa si no non mi ti ci vi al allo alla ai agli alle del dello della dei degli delle dal '
            + 'dalla nel nella nei sul sulla sono ho hai ha devo posso voglio faccio fare fa puo questo questa mio mia miei').split(' '));

        const plain = (value) => value.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/[’']/g, ' ');

        // Senza la vocale finale «bonifico» trova anche «bonifici»
        const stem = (word) => {
            if (word.length >= 5) {
                return word.replace(/[aeiou]+$/, '');
            }

            return word.length === 4 ? word.replace(/[aeiou]$/, '') : word;
        };

        let entries = null;
        let found = [];

        const button = (label, onClick) => {
            const element = document.createElement('button');
            element.type = 'button';
            element.append(label);
            element.addEventListener('click', onClick);

            return element;
        };

        const clearResults = () => {
            results.hidden = true;
            results.replaceChildren();
            text.querySelectorAll('.here').forEach((element) => element.classList.remove('here'));
        };

        const goTo = (element, keepSearch = false) => {
            if (!element) {
                return;
            }

            clearResults();
            element.scrollIntoView({ block: /^H/.test(element.tagName) ? 'start' : 'center' });
            element.classList.add('here');
            setTimeout(() => element.classList.remove('here'), 3500);

            if (!keepSearch) {
                search.value = '';
            }

            element.tabIndex = -1;
            element.focus({ preventScroll: true });
        };

        const buildIndex = () => {
            const title = document.createElement('h2');
            title.textContent = 'Indice';
            index.append(title);

            text.querySelectorAll('h2[id], h3[id]').forEach((heading) => {
                const isSub = heading.tagName === 'H3';
                const row = document.createElement('div');
                const link = button(heading.textContent, () => goTo(heading));
                link.className = 'link';
                row.style.paddingLeft = isSub ? '22px' : '0';
                link.style.fontWeight = isSub ? '400' : '';
                row.append(link);
                index.append(row);
            });
        };

        const buildEntries = () => {
            let chapter = '';
            let section = '';
            entries = [];

            for (const element of text.querySelectorAll('h2, h3, p, li, tbody tr')) {
                if (index.contains(element) || (element.tagName === 'P' && (element.closest('li') || !element.textContent.trim()))) {
                    continue;
                }

                if (element.tagName === 'H2') {
                    chapter = element.textContent;
                    section = '';
                } else if (element.tagName === 'H3') {
                    section = element.textContent;
                }

                entries.push({
                    element,
                    isHeading: /^H/.test(element.tagName),
                    place: section ? `${chapter} › ${section}` : chapter,
                    heading: plain(section || chapter),
                    text: element.tagName === 'TR' ? [...element.cells].map((cell) => cell.textContent).join(': ') : element.textContent,
                });
            }
        };

        const highlight = (value, stems) => {
            const fragment = document.createDocumentFragment();
            const simple = plain(value);

            if (simple.length !== value.length) {
                fragment.append(value);
                return fragment;
            }

            let from = 0;

            for (const match of simple.matchAll(/[a-z0-9]+/g)) {
                if (stems.some((part) => match[0].startsWith(part))) {
                    const mark = document.createElement('mark');
                    mark.textContent = value.slice(match.index, match.index + match[0].length);
                    fragment.append(value.slice(from, match.index), mark);
                    from = match.index + match[0].length;
                }
            }

            fragment.append(value.slice(from));

            return fragment;
        };

        const runSearch = () => {
            const query = search.value.trim();

            if (query.length < 2) {
                clearResults();
                return;
            }

            const words = plain(query).split(/[^a-z0-9]+/).filter((word) => word.length > 1);
            const useful = words.filter((word) => !COMMON.has(word));
            const stems = (useful.length ? useful : words).map(stem);
            const patterns = stems.map((part) => new RegExp(`(^|[^a-z0-9])${part}`));

            const scored = entries.map((entry, position) => {
                const body = plain(entry.text);
                const inText = patterns.filter((pattern) => pattern.test(body)).length;
                const inHeading = patterns.filter((pattern) => pattern.test(entry.heading)).length;
                const matched = patterns.filter((pattern) => pattern.test(body) || pattern.test(entry.heading)).length;

                return { ...entry, position, matched, score: inText ? matched * 10 + inHeading * 4 + (entry.isHeading ? 6 : 0) + inText : 0 };
            }).filter((entry) => entry.score);

            const best = Math.max(0, ...scored.map((entry) => entry.matched));
            const perPlace = {};

            found = scored
                .filter((entry) => entry.matched === best)
                .sort((a, b) => b.score - a.score || a.position - b.position)
                .filter((entry) => (perPlace[entry.place] = (perPlace[entry.place] || 0) + 1) <= 2)
                .slice(0, 12);

            results.replaceChildren(...found.map((entry) => {
                const title = document.createElement('b');
                title.append(entry.isHeading ? highlight(entry.place, stems) : entry.place);
                const item = button(title, () => goTo(entry.element, true));

                if (!entry.isHeading) {
                    const extract = document.createElement('div');
                    extract.style.fontSize = '14px';
                    extract.append(highlight(entry.text.length > 170 ? `${entry.text.slice(0, 170)}…` : entry.text, stems));
                    item.append(extract);
                }

                return item;
            }));

            if (!found.length) {
                const empty = document.createElement('p');
                empty.textContent = 'Nessun risultato. Prova con una parola sola, per esempio «fattura», «saldo» o «copia».';
                results.append(empty);
            }

            results.hidden = false;
            results.scrollTop = 0;
        };

        const open = () => {
            if (!entries) {
                buildIndex();
                buildEntries();
            }

            search.value = '';
            clearResults();
            dialog.showModal();
            text.scrollTo(0, 0);
            search.focus();
        };

        const actions = {
            open,
            close: () => dialog.close(),
            tab: () => goTo(document.getElementById(dialog.dataset.help)),
            index: () => {
                clearResults();
                search.value = '';
                text.scrollTo(0, 0);
            },
        };

        document.querySelectorAll('[data-manual]').forEach((element) => {
            element.addEventListener('click', () => actions[element.dataset.manual]());
        });
        search.addEventListener('input', runSearch);
        search.addEventListener('keydown', (event) => {
            if (event.key === 'Enter' && found.length && !results.hidden) {
                event.preventDefault();
                goTo(found[0].element, true);
            }
        });
    })();
</script>
