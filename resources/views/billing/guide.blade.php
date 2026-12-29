@php
    $user = auth()->user();
    $canImport = $user->canImportInvoices();
    $canEdit = $user->canEditInvoices();
    $canTreasury = $user->canViewTreasury();
    $canEditTreasury = $user->canEditTreasury();
    $canOwners = $user->canViewOwnersWithdrawal();
    $canBackup = $user->canBackupBilling();

    // Che cosa cerca => pagina, solo per quelle che l'utente può aprire
    $places = array_filter([
        ['Vedere tutte le fatture, emesse e ricevute', 'Fatture', 'fatture.table', true],
        ['Caricare le fatture dell\'Agenzia delle Entrate', 'Importa fatture', 'fatture.import', $canImport],
        ['Registrare una fattura a mano', 'Registra fattura', 'fatture.create', $canEdit],
        ['Sapere chi ci deve pagare e da quanto è in ritardo', 'Scadenzario', 'fatture.scadenze', true],
        ['Sapere quanto ci costano i ritardi', 'Scadenzario', 'fatture.scadenze', true],
        ['Vedere fatturato'.($canTreasury ? ' e costi' : '').' di un anno', 'Report Fatturato', 'reports.fatturato', true],
        ['Cercare o correggere un cliente o un fornitore', 'Rubrica', 'fatture.contatti', true],
        ['Caricare i movimenti della banca', 'Importa estratto conto', 'tesoreria.import', $canEditTreasury],
        ['Cercare un movimento del conto o abbinarlo a una fattura', 'Movimenti bancari', 'tesoreria.movimenti', $canTreasury],
        ['Archiviare le ricevute dei bonifici', 'Carica ricevute', 'tesoreria.bonifici.import', $canEditTreasury],
        ['Vedere i bonifici in attesa', 'Bonifici', 'tesoreria.bonifici', $canTreasury],
        ['Sapere quanti soldi avremo a fine mese', 'Previsione di cassa', 'tesoreria.previsione', $canTreasury],
        ['Gestire stipendi, affitto e altre spese fisse', 'Previsione di cassa', 'tesoreria.previsione', $canTreasury],
        ['Capire chi paga di più e dopo quanti giorni', 'Clienti, fornitori e spese', 'reports.clienti-fornitori', $canTreasury],
        ['Vedere i bonifici fatti o ricevuti, nome per nome', 'Clienti, fornitori e spese', 'reports.clienti-fornitori', $canTreasury],
        ['Sapere per quanto bastano i soldi sul conto', 'Costi e autonomia', 'reports.tesoreria', $canTreasury],
        ['Sapere quanto deve entrare per il prelievo dei soci', 'Prelievo soci', 'reports.prelievo-soci', $canOwners],
        ['Cambiare i dati dell\'azienda'.($canEditTreasury ? ', i conti e le categorie' : ''), 'Impostazioni', 'fatture.impostazioni', $user->canManageBillingSettings()],
        ['Salvare una copia di tutti i dati', 'Impostazioni', 'fatture.impostazioni', $canBackup],
    ], fn (array $place) => $place[3]);
@endphp
<x-layout>
    <div class="container billing-guide" x-data="billingGuide">
        <div class="row justify-content-center">
            <div class="col-12 col-lg-10 mt-3">
                <div class="d-flex flex-wrap justify-content-center align-items-center gap-3">
                    <h1 class="text-center mb-0">Guida alla fatturazione</h1>
                    <x-billing.print-button />
                </div>
                <div class="my-4 d-print-none" role="search">
                    <label class="form-label" for="guide-search">Cerca nella guida</label>
                    <input type="search" id="guide-search" class="form-control form-control-lg" x-model.debounce.150ms="query" autocomplete="off" placeholder="Per esempio: scadenza, IVA, ritardo">
                    <p class="small text-body-secondary mt-2 mb-0" role="status" x-text="message"></p>
                </div>
                <nav class="mb-4 d-print-none" aria-label="Argomenti" x-show="topics.length" x-cloak>
                    <ul class="list-unstyled d-flex flex-wrap gap-2 mb-0">
                        <template x-for="topic in topics" :key="topic.id">
                            <li><a class="btn btn-sm btn-outline-primary" :href="`#${topic.id}`" x-text="topic.heading"></a></li>
                        </template>
                    </ul>
                </nav>

                <x-billing.guide-section id="inizio" heading="Prima di iniziare">
                    <ul class="mb-0">
                        <li><strong>Non invia fatture.</strong> Le fatture vere si fanno sempre con il gestionale: qui si registrano o si importano.</li>
                        @if ($canTreasury)
                            <li><strong>Non muove soldi.</strong> Non è collegato alla banca: registrare un bonifico qui non lo esegue.</li>
                        @endif
                        <li>Accanto al titolo di ogni pagina il pulsante <strong>?</strong> apre questa guida al punto giusto.</li>
                        <li>I pulsanti <strong>Stampa</strong> aprono la finestra di stampa: da lì si può anche salvare in PDF.</li>
                    </ul>
                </x-billing.guide-section>

                <x-billing.guide-section id="dove" heading="Dove trovo quello che cerco" keywords="menu pagina scheda">
                    <div class="overflow-auto">
                        <table class="table table-sm mb-0">
                            <thead><tr><th scope="col">Voglio…</th><th scope="col">Apro</th></tr></thead>
                            <tbody>
                                @foreach ($places as [$goal, $page, $route])
                                    <tr><td>{{ $goal }}</td><td><a href="{{ route($route) }}">{{ $page }}</a></td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </x-billing.guide-section>

                @if ($canImport)
                    <x-billing.guide-section id="importa-fatture" heading="Caricare le fatture dell'Agenzia delle Entrate" keywords="xml p7m zip corrispettivi">
                        <ol>
                            <li>Scarica lo ZIP o gli XML da «Fatture e Corrispettivi». Non serve aprire lo ZIP.</li>
                            <li>Apri <strong>Importa fatture</strong>, scegli i file e clicca <strong>Analizza i file</strong>.</li>
                            <li>Controlla che cosa è nuovo, che cosa c'è già e che cosa è stato scartato, poi conferma.</li>
                        </ol>
                        <p class="mb-0">Le fatture già presenti non si duplicano, anche se le avevi registrate a mano. I clienti e i fornitori nuovi si aggiungono alla rubrica. Integrazioni e autofatture (da TD16 a TD20) non si importano: ripeterebbero costi già contati.</p>
                    </x-billing.guide-section>
                @endif

                @if ($canEdit)
                    <x-billing.guide-section id="registra-fattura" heading="Registrare una fattura a mano" keywords="inserire aggiungere nota di credito reverse charge split payment rata pdf">
                        <ol>
                            <li>In <strong>Fatture</strong> clicca <strong>+</strong> e scegli se è emessa a un cliente o ricevuta da un fornitore.</li>
                            <li>Scegli il contatto e scrivi numero e data, come sulla fattura.</li>
                            <li>Scrivi l'imponibile, cioè l'importo senza IVA, e scegli l'IVA indicata sulla fattura.</li>
                            <li>Scegli dopo quanti giorni va pagata, oppure scrivi le date a mano. Puoi dividerla in più rate.</li>
                            <li>Se vuoi allega il PDF, controlla che il totale sia uguale a quello della fattura e salva.</li>
                        </ol>
                        <p class="mb-0">Di una fattura importata si possono cambiare solo scadenze, causale e allegati: il resto è quello del documento fiscale. Una <strong>nota di credito</strong> si registra allo stesso modo, scegliendo il tipo di documento e la fattura da ridurre.</p>
                    </x-billing.guide-section>
                @endif

                <x-billing.guide-section id="scadenzario" heading="Vedere chi deve ancora pagare" keywords="scaduta ritardo incassata pagata sollecito credito">
                    <p>Apri lo <strong>Scadenzario</strong>: ogni riga è una rata, con quanto resta da pagare e da quanti giorni è in ritardo. <strong>Mese per mese</strong> mostra quanto deve entrare e il totale dell'anno: clicca su un mese per vedere le sue rate.</p>
                    @if ($canEdit)
                        <ul class="mb-0">
                            <li><strong>È stata pagata</strong>: apri i pagamenti della rata, scrivi importo e data e clicca <strong>Registra</strong>. Vale anche per un pagamento parziale.</li>
                            <li><strong>Pagherà più tardi</strong>: scrivi la <strong>Data prevista</strong>. La scadenza della fattura non cambia.</li>
                            <li><strong>C'è una nota di credito</strong>: con <strong>Usa una nota di credito</strong> la togli dal residuo.</li>
                            <li><strong>Hai sbagliato</strong>: accanto al pagamento clicca <strong>Annulla</strong>.</li>
                        </ul>
                    @endif
                </x-billing.guide-section>

                <x-billing.guide-section id="ritardi" heading="Sapere quanto ci costano i ritardi" keywords="mora interessi inflazione perdita 40 euro">
                    <p>In fondo allo <strong>Scadenzario</strong> scegli l'anno in <strong>Quanto costano i ritardi</strong>. Per ogni fattura leggi quanto valore abbiamo perso con l'inflazione e quanta mora si può chiedere al cliente. Il totale è diviso tra fatture non pagate e fatture pagate in ritardo.</p>
                    <p class="mb-0">Il tasso di mora cambia a gennaio e a luglio{{ $canEditTreasury ? ': si aggiorna nelle Impostazioni' : '' }}. Prima di chiedere la mora a un cliente, parlane con il responsabile.</p>
                </x-billing.guide-section>

                <x-billing.guide-section id="fatturato" heading="Vedere il fatturato di un anno" keywords="ricavi incassi utile guadagno report grafico excel">
                    <p>Apri <strong>Report Fatturato</strong> e scegli l'anno: trovi il fatturato con e senza IVA e l'incassato, mese per mese e per cliente. Clicca su un mese per vedere le sue fatture.</p>
                    @if ($canTreasury)
                        <p>Accanto ci sono i <strong>costi</strong>, cioè i soldi usciti dal conto. Clicca su un tipo di costo, per esempio Stipendi, per vedere tutti i movimenti e la somma.</p>
                    @endif
                    <p class="mb-0">Il fatturato conta le fatture fatte, anche se non sono ancora pagate; l'incassato conta solo i soldi arrivati. Per questo sono diversi. {{ $canTreasury ? 'Fatturato meno costi non è l\'utile: quello lo calcola il commercialista.' : '' }} Leggi gli avvisi in giallo: dicono che cosa manca.</p>
                </x-billing.guide-section>

                <x-billing.guide-section id="rubrica" heading="Usare la rubrica" keywords="cliente fornitore contatto partita iva pec{{ $canTreasury ? ' iban' : '' }}">
                    <p @class(['mb-0' => ! $canTreasury])>La <strong>Rubrica</strong> contiene clienti e fornitori. Molti si aggiungono da soli quando importi le fatture. Un contatto con fatture registrate non si può eliminare. Se il contatto è anche un'impresa di NEwizard, puoi collegarla.</p>
                    @if ($canTreasury)
                        <p class="mb-0">Prima di pagare un fornitore confronta l'IBAN con quello della sua fattura. Se l'IBAN cambia, chiedi conferma <strong>a voce</strong>: è la truffa più comune.</p>
                    @endif
                </x-billing.guide-section>

                @if ($canEditTreasury)
                    <x-billing.guide-section id="estratto-conto" heading="Caricare i movimenti della banca" keywords="importa csv excel pdf mybox credem saldo doppioni">
                        <ol>
                            <li>Scarica dalla banca il file dei movimenti: CSV, Excel oppure il PDF di Mybox.</li>
                            <li>Apri <strong>Importa estratto conto</strong>, scegli il conto e il file, poi clicca <strong>Analizza il file</strong>.</li>
                            <li>Leggi se <strong>i conti tornano</strong>: saldo iniziale più movimenti deve dare il saldo finale.</li>
                            <li>Controlla l'elenco. Con <strong>Salta</strong> escludi una riga; nei PDF le due frecce cambiano un'entrata in uscita e viceversa.</li>
                            <li>Clicca <strong>Importa i movimenti</strong>.</li>
                        </ol>
                        <p>I movimenti già presenti si riconoscono da data e importo e non si duplicano: puoi caricare periodi che si sovrappongono. Hai caricato il file sbagliato? In <strong>Movimenti bancari</strong> cerca il file tra gli estratti conto e clicca <strong>Elimina</strong>: spariscono i suoi movimenti e i pagamenti che ne derivano.</p>
                        <p class="mb-0">Un PDF può contenere più estratti conto. Se per un mese contiene solo i singoli bonifici, un avviso lo dice: stipendi e F24 di quel mese mancano ancora. Le scansioni non si leggono.</p>
                    </x-billing.guide-section>
                @endif

                @if ($canTreasury)
                    <x-billing.guide-section id="movimenti" heading="Cercare un movimento e abbinarlo" keywords="incasso fattura categoria giro collegare riconciliare">
                        <p @class(['mb-0' => ! $canEditTreasury])>In <strong>Movimenti bancari</strong> cerchi per descrizione, data, categoria o abbinamento. Gli importi negativi sono soldi usciti, quelli positivi soldi entrati.</p>
                        @if ($canEditTreasury)
                            <p>In alto trovi gli <strong>Abbinamenti proposti</strong>. Quelli già spuntati sono sicuri: la causale cita la fattura, con cliente e importo giusti. Gli altri coincidono solo per l'importo, quindi controllali. Una fattura diventa pagata solo quando clicchi <strong>Conferma i selezionati</strong>.</p>
                            <p class="mb-0">Per abbinare a mano apri il movimento: puoi dividere un incasso tra più fatture, collegare un bonifico o una spesa prevista, cambiare la categoria o segnare un giro tra conti propri, che resta fuori da incassi e costi.</p>
                        @endif
                    </x-billing.guide-section>

                    <x-billing.guide-section id="bonifici" heading="Archiviare e ritrovare i bonifici" keywords="ricevuta distinta cro trn iban beneficiario attesa pdf">
                        @if ($canEditTreasury)
                            <ol>
                                <li>Scarica dalla banca la ricevuta o la distinta in PDF.</li>
                                <li>In <strong>Bonifici</strong> clicca <strong>Carica ricevute</strong> e scegli uno o più PDF.</li>
                                <li>Controlla beneficiario, IBAN, importo e data. Leggi gli avvisi: segnalano un IBAN diverso da quello in rubrica, un nome che la banca non riconosce o un bonifico già archiviato.</li>
                                <li>Clicca <strong>Archivia i bonifici</strong>.</li>
                            </ol>
                        @endif
                        <p class="mb-0">Un bonifico è <strong>in attesa</strong> finché non è abbinato al movimento con cui esce dal conto. Per vedere tutti quelli fatti a una persona, o ricevuti da un cliente, clicca <strong>Per nome</strong>: in fondo c'è la somma.</p>
                    </x-billing.guide-section>

                    <x-billing.guide-section id="previsione" heading="Sapere quanto avremo a fine mese" keywords="saldo giacenza futuro cassa rosso stipendi affitto f24 ricorrenti presunte">
                        <p>La <strong>Previsione di cassa</strong> parte dal saldo del conto, toglie le spese ancora da pagare e aggiunge le fatture da incassare. Se il conto rischia di andare sotto zero, un avviso dice da quale giorno.</p>
                        <p>Le fatture già scadute non vengono contate, perché non si sa quando arriveranno: se lo sai, scrivi la <strong>Data prevista</strong> nello Scadenzario.</p>
                        @if ($canEditTreasury)
                            <ul class="mb-0">
                                <li><strong>Voci di ogni mese</strong>: stipendi, affitto, canoni. Scrivi nome, importo e giorno del mese.</li>
                                <li><strong>Spese presunte</strong>: una spesa sola, per vedere che effetto fa prima di farla. Togli la spunta per vedere il saldo senza.</li>
                                <li>Nel menu di ogni riga: <strong>Segna come pagata</strong> quando i soldi sono usciti, <strong>Salta questo mese</strong> se non si paga, <strong>Termina da questo mese</strong> se è finita.</li>
                            </ul>
                        @endif
                    </x-billing.guide-section>

                    <x-billing.guide-section id="analisi" heading="Analizzare clienti, fornitori e spese" keywords="grafico classifica giorni pagamento categoria periodo dove vanno i soldi">
                        <p><strong>Clienti, fornitori e spese</strong> ha tre viste: quanto ci hanno pagato i clienti e dopo quanti giorni, quanto abbiamo pagato i fornitori, dove vanno i soldi per tipo di spesa. Scegli il periodo, poi clicca su un nome o su una categoria per vedere i movimenti e la somma.</p>
                        <p class="mb-0">I giorni si contano dalle fatture abbinate. <strong>Data stimata</strong> vuol dire che manca la data della fattura ed è ricavata dai numeri vicini.</p>
                    </x-billing.guide-section>

                    <x-billing.guide-section id="autonomia" heading="Sapere per quanto bastano i soldi" keywords="costi fissi autonomia resistere pareggio media">
                        <p><strong>Costi e autonomia</strong> dice per quanti giorni bastano i soldi sul conto se nessun cliente paga, e quanto bisogna incassare ogni mese per stare in pari.</p>
                        <p class="mb-0">In <strong>Costi per categoria</strong> {{ $canEditTreasury ? 'metti la spunta alle' : 'sono segnate le' }} spese fisse, quelle che si pagano anche quando c'è poco lavoro. Sono medie: con almeno sei mesi di estratti conto il risultato è più affidabile.</p>
                    </x-billing.guide-section>
                @endif

                @if ($canOwners)
                    <x-billing.guide-section id="prelievo" heading="Calcolare il prelievo dei soci" keywords="dividendi utili tasse ritenuta riserva legale">
                        <ol>
                            <li>In <strong>Prelievo soci</strong> scrivi quanti sono i soci e quanto vuole ricevere ognuno in un anno.</li>
                            <li>Confronta <strong>Senza tasse</strong> e <strong>Con le tasse</strong>: dicono quanto deve entrare ogni mese.</li>
                            <li>Per fare una prova scrivi altri importi in entrate e uscite al mese. Se li lasci vuoti valgono le medie dei movimenti.</li>
                            <li>In fondo leggi, mese per mese, quanto si può prelevare lasciando in cassa la cifra minima che hai scelto.</li>
                        </ol>
                        <p class="mb-0">È una stima sui soldi del conto, non sul bilancio. Prima di prelevare lascia in cassa gli stipendi e gli F24 che devono ancora uscire e chiedi conferma al commercialista.</p>
                    </x-billing.guide-section>
                @endif

                @if ($user->canManageBillingSettings())
                    <x-billing.guide-section id="impostazioni" heading="Cambiare le impostazioni" keywords="azienda partita iva{{ $canEditTreasury ? ' conto iban tasso mora categorie regole' : '' }}">
                        @if ($canEdit)
                            <p @class(['mb-0' => ! $canEditTreasury])><strong>Dati azienda</strong>: la partita IVA serve a capire se una fattura importata è emessa o ricevuta. Senza, l'importazione non parte.</p>
                        @endif
                        @if ($canEditTreasury)
                            <p class="mb-0">Qui trovi anche i <strong>conti</strong>, con il saldo da scrivere a mano se nessun estratto conto lo contiene, i <strong>tassi</strong> per il costo dei ritardi e le <strong>categorie di spesa</strong>, con i testi che le fanno riconoscere da sole.</p>
                        @endif
                    </x-billing.guide-section>
                @endif

                @if ($canBackup)
                    <x-billing.guide-section id="copia" heading="Salvare una copia dei dati" keywords="backup ripristinare ricaricare sicurezza zip">
                        <ol>
                            <li>In fondo alle <strong>Impostazioni</strong> clicca <strong>Salva una copia</strong>: si scarica un file con tutti i dati e gli allegati.</li>
                            <li>Conservalo in un posto sicuro e non mandarlo per email: contiene IBAN e stipendi leggibili.</li>
                        </ol>
                        <p class="mb-0">Per rimettere i dati scegli quel file in <strong>Ricarica una copia</strong> e confronta i numeri. Attenzione: la copia <strong>sostituisce</strong> tutti i dati presenti in quel momento, per tutti gli utenti.</p>
                    </x-billing.guide-section>
                @endif

                <x-billing.guide-section id="ogni-mese" heading="Che cosa fare ogni mese" keywords="ordine routine controllo">
                    <ol class="mb-0">
                        @if ($canEditTreasury)
                            <li>Carica i movimenti da <strong>Importa estratto conto</strong> e le ricevute da <strong>Bonifici</strong>.</li>
                        @endif
                        @if ($canImport)
                            <li>Carica le fatture da <strong>Importa fatture</strong>.</li>
                        @elseif ($canEdit)
                            <li>Registra le fatture nuove in <strong>Fatture</strong>.</li>
                        @endif
                        @if ($canEditTreasury)
                            <li>In <strong>Movimenti bancari</strong> conferma gli abbinamenti proposti.</li>
                        @endif
                        <li>Nello <strong>Scadenzario</strong> guarda chi è in ritardo.</li>
                        @if ($canTreasury)
                            <li>In <strong>Previsione di cassa</strong> controlla le spese del mese e leggi il saldo previsto.</li>
                        @endif
                        <li>In <strong>Report Fatturato</strong> guarda come va l'anno e che cosa manca.</li>
                        @if ($canBackup)
                            <li>Nelle <strong>Impostazioni</strong> salva una copia dei dati.</li>
                        @endif
                    </ol>
                </x-billing.guide-section>

                <x-billing.guide-section id="problemi" heading="Se qualcosa non torna" keywords="errore sbagliato manca aiuto non funziona">
                    <dl class="mb-0">
                        <dt>Una fattura pagata risulta ancora da incassare</dt>
                        <dd>{{ $canEditTreasury ? 'Conferma l\'abbinamento in Movimenti bancari, oppure registra il pagamento nello Scadenzario.' : ($canEdit ? 'Registra il pagamento nello Scadenzario.' : 'Chiedi a chi gestisce le fatture di registrare il pagamento.') }}</dd>
                        @if ($canEdit)
                            <dt>NEwizard dice che la fattura è già presente</dt>
                            <dd>Cerca quel numero in Fatture: qualcuno l'ha già inserita o importata.</dd>
                        @endif
                        <dt>L'incassato è più basso di quello che ti aspetti</dt>
                        <dd>Conta solo i pagamenti registrati. Controlla gli avvisi in giallo del Report Fatturato.</dd>
                        @if ($canTreasury)
                            <dt>Il saldo previsto è sbagliato</dt>
                            <dd>Controlla la data del saldo del conto, le spese già pagate e gli abbinamenti da confermare: finché non li confermi, una spesa può essere contata due volte.</dd>
                            <dt>Un cliente o un mese non compare nelle analisi</dt>
                            <dd>Allarga il periodo, oppure carica l'estratto conto di quel mese.</dd>
                        @endif
                        @if ($canEditTreasury)
                            <dt>Un bonifico paga più fatture, ma restano da incassare</dt>
                            <dd>Devono essere registrate tutte. Poi abbina il movimento dividendo l'importo.</dd>
                            <dt>Il PDF della banca non si legge</dt>
                            <dd>Se è una scansione o ha una password non si può leggere: scarica quello originale, oppure il CSV.</dd>
                        @endif
                        <dt>Una pagina di questa guida non c'è nel tuo menu</dt>
                        <dd class="mb-0">Dipende dai permessi del tuo ruolo: chiedi all'amministratore.</dd>
                    </dl>
                </x-billing.guide-section>

                <x-billing.guide-section id="parole" heading="Parole difficili" keywords="glossario significato vuol dire">
                    <dl class="row mb-0">
                        @foreach (array_filter([
                            'Imponibile' => 'L\'importo della fattura senza IVA.',
                            'Fattura emessa' => 'Fatta da noi a un cliente.',
                            'Fattura ricevuta' => 'Fatta a noi da un fornitore.',
                            'Nota di credito' => 'Documento che annulla o riduce una fattura.',
                            'Residuo' => 'Quanto resta da pagare di una fattura o di una rata.',
                            'Reverse charge' => 'Fattura senza IVA: la versa il cliente.',
                            'Split payment' => 'Il cliente ci paga solo l\'imponibile e versa lui l\'IVA allo Stato.',
                            'Ritenuta d\'acconto' => 'Parte del compenso che il cliente versa allo Stato al posto nostro.',
                            'Interessi di mora' => 'Quello che il cliente deve in più se paga in ritardo.',
                            'Inflazione' => 'L\'aumento dei prezzi: con gli stessi soldi si compra meno.',
                            'Estratto conto' => $canTreasury ? 'L\'elenco dei movimenti della banca.' : null,
                            'Giro tra conti propri' => $canTreasury ? 'Soldi spostati da un nostro conto a un altro: non sono né incassi né costi.' : null,
                            'CRO e TRN' => $canTreasury ? 'Il codice che identifica un bonifico.' : null,
                            'Costi fissi' => $canTreasury ? 'Spese che si pagano anche quando c\'è poco lavoro.' : null,
                            'Ritenuta sui dividendi' => $canOwners ? 'La tassa che paga il socio quando preleva gli utili.' : null,
                            'Riserva legale' => $canOwners ? 'Parte degli utili che per legge resta in azienda.' : null,
                        ]) as $word => $meaning)
                            <dt class="col-sm-4">{{ $word }}</dt>
                            <dd class="col-sm-8">{{ $meaning }}</dd>
                        @endforeach
                    </dl>
                </x-billing.guide-section>
            </div>
        </div>
    </div>
    {{-- Nella pagina non ci sono componenti Livewire: senza questa riga Alpine non verrebbe caricato --}}
    @livewireScripts
    @include('billing.print')
    <style>
        ::highlight(billing-guide) { background-color: #ffe08a; color: #1f1f1f; }
        @media print { .billing-guide-section { display: block !important; } }
    </style>
    <script>
        document.addEventListener('alpine:init', () => Alpine.data('billingGuide', () => ({
            query: '',
            sections: [],
            topics: [],
            message: '',

            init() {
                this.sections = [...this.$el.querySelectorAll('.billing-guide-section')].map((element) => ({
                    element,
                    id: element.id,
                    heading: element.querySelector('h2').textContent,
                    text: this.normalize(element.textContent + ' ' + element.dataset.keywords),
                }));
                this.search();
                this.$watch('query', () => this.search());
            },

            // Senza accenti e senza maiuscole: chi cerca scrive in fretta
            normalize: (text) => text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase(),

            search() {
                const words = this.normalize(this.query).split(/\s+/).filter((word) => word.length > 1);
                const found = this.sections.filter((section) => words.every((word) => section.text.includes(word)));
                this.sections.forEach((section) => section.element.classList.toggle('d-none', ! found.includes(section)));
                this.topics = found;
                this.message = ! words.length ? '' : found.length
                    ? (found.length === 1 ? '1 argomento trovato' : `${found.length} argomenti trovati`)
                    : 'Nessun risultato. Prova con una parola sola, per esempio «fattura» o «scadenza».';
                this.highlight(words, found);
            },

            highlight(words, found) {
                if (! window.CSS?.highlights) {
                    return;
                }

                const ranges = [];

                for (const section of words.length ? found : []) {
                    const walker = document.createTreeWalker(section.element, NodeFilter.SHOW_TEXT);

                    while (walker.nextNode()) {
                        const text = walker.currentNode.textContent;
                        const plain = this.normalize(text);

                        // Se togliere gli accenti ha cambiato la lunghezza le posizioni non corrispondono più
                        if (plain.length !== text.length) {
                            continue;
                        }

                        for (const word of words) {
                            for (let at = plain.indexOf(word); at !== -1; at = plain.indexOf(word, at + word.length)) {
                                const range = new Range();
                                range.setStart(walker.currentNode, at);
                                range.setEnd(walker.currentNode, at + word.length);
                                ranges.push(range);
                            }
                        }
                    }
                }

                CSS.highlights.set('billing-guide', new Highlight(...ranges));
            },
        })));
    </script>
</x-layout>
