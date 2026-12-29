# Modulo Fatturazione: design

Stato: sviluppato su `main`. Approvato il 28/12/2026, rivisto il 29/12/2026: l'interfaccia deve essere quella del pacchetto inviato dal cliente. Restano la prova dei PDF della banca su file reali e il collegamento a lavorazioni e decommissioning.

## Obiettivo

Portare in NEwizard il pacchetto `newizard-fatturazione`, preparato da chi userà il modulo.

- **L'interfaccia è la sua.** Schede, ordine, nomi, campi, colonne, testi e comportamenti restano quelli del pacchetto. Chi lo ha preparato deve ritrovare tutto dove l'ha messo.
- **La struttura è la nostra.** Tabelle relazionali, Livewire, permessi del catalogo, allegati `Media`, test. Il pacchetto era una pagina HTML/JavaScript che salvava tutto in un solo documento JSON.

Quando una scelta tecnica cambierebbe ciò che il cliente vede, prevale il pacchetto. Le eccezioni sono elencate in [Differenze dal pacchetto](#differenze-dal-pacchetto).

### Fuori ambito

- "Nuova fattura" e "Simula invio": nel pacchetto erano una prova. Le fatture si emettono con il gestionale; in NEwizard si importano o si registrano. Emetterle da qui richiederebbe righe, numerazione, XML validato e un intermediario, quindi una spec separata.
- Collegamento diretto alla banca o al cassetto fiscale.
- Contabilità ufficiale, bilancio, registri IVA.

## Schede

Una sola voce "Fatturazione" nella navbar apre la prima scheda consentita. Nelle pagine del modulo, subito sotto, compare una seconda barra con le schede e il pulsante "?" (`x-billing.navbar`); sotto i 992 px si chiude in un pulsante con il nome della scheda aperta. Nomi e ordine sono in `App\Support\Billing\BillingTab`; ogni scheda è un componente in `App\Livewire\Billing`.

| Scheda | Rotta `/fatturazione/…` | Contenuto | Permesso oltre a `fatture.access` |
|---|---|---|---|
| Importa | `importa` | Estratto conto della banca, fatture dell'Agenzia delle Entrate | `fatture.import` o `tesoreria.edit` |
| Emesse | `emesse` | Fatture emesse, inserimento di quelle già fatte con il gestionale | |
| Ricevute | `ricevute` | Fatture per fornitore, con il bonifico che le paga | |
| Scadenze fatture | `scadenze` | Elenco scadenze, mese per mese, costo dei ritardi | |
| Entrate e uscite | `entrate-uscite` | Saldo previsto per il mese e i tre successivi, spese presunte | `tesoreria.access` |
| Voci ricorrenti | `voci-ricorrenti` | Spese fisse, modificabili nella tabella | `tesoreria.access` |
| Movimenti banca | `movimenti` | Movimenti importati e a che cosa sono collegati | `tesoreria.access` |
| Bonifici | `bonifici` | Ricevute archiviate, bonifici per beneficiario e per cliente | `tesoreria.access` |
| Analisi | `analisi` | Clienti, fornitori, dove vanno i soldi, quanto resistiamo, prelievo soci | `tesoreria.access`; prelievo soci anche `tesoreria.soci` |
| Fatturato e costi | `fatturato-costi` | Fatturato dell'anno, costi per tipo | costi e incassi solo con `tesoreria.access` |
| Rubrica | `rubrica` | Clienti e fornitori | |
| Dati azienda | `azienda` | Dati dell'azienda, copia dei dati | `fatture.edit` o `tesoreria.edit` |

Il pulsante "?" apre il manuale del cliente, con ricerca, sul capitolo della scheda aperta. Il manuale è in `resources/views/billing/manual-text.blade.php`; le immagini sono in `public/images/billing`.

La pagina "Conti e tipi di spesa" non esisteva nel pacchetto, dove conti e categorie erano scritti nel codice. Sta nel menu Gestione (`/fatturazione/impostazioni`, permesso `tesoreria.edit`), fuori dalle schede del cliente.

Lo stile è in `resources/views/billing/styles.blade.php`, valido solo dentro `.fatt`: riprende quello del pacchetto e segue il tema chiaro o scuro di NEwizard.

## Permessi

| Permesso | Consente |
|---|---|
| `fatture.access` | Fatture emesse e ricevute, scadenze, fatturato, rubrica |
| `fatture.edit` | Registrare e modificare fatture, contatti, incassi e dati azienda |
| `fatture.import` | Importare le fatture elettroniche; serve anche `fatture.edit` |
| `fatture.delete` | Eliminare fatture |
| `fatture.export` | Salvare e ricaricare la copia dei dati, insieme a tutti gli altri permessi del modulo |
| `tesoreria.access` | Movimenti, bonifici, IBAN, entrate e uscite, voci ricorrenti, analisi |
| `tesoreria.edit` | Importare estratti conto, collegare movimenti, gestire bonifici, voci ricorrenti, conti e tipi di spesa |
| `tesoreria.soci` | Prelievo soci |

- I movimenti della banca mostrano gli stipendi: per questo hanno un gruppo a parte, che richiede sempre anche `fatture.access`.
- Il ruolo `admin` riceve tutto con `PermissionCatalog::sync()`, per scelta confermata il 28/12/2026.
- Un utente senza `tesoreria.access` non riceve movimenti, IBAN o descrizioni della banca, nemmeno nello stato Livewire.

## Dati

Nomi in inglese, etichette in italiano. Importi in `decimal(12,2)`; i calcoli in `app/Domain` lavorano in centesimi interi e ricevono la data odierna come parametro. "Oggi" è quello di `Europe/Rome`.

| Tabella | Contenuto |
|---|---|
| `billing_contacts` | Rubrica; `company_id` la collega alle imprese di NEwizard |
| `billing_settings` | Una riga: dati azienda, giacenza del conto, tassi, valori del prelievo soci |
| `invoices` | Emesse e ricevute; `dedupe_key` unica impedisce i doppioni anche con due salvataggi contemporanei |
| `invoice_dues` | Scadenza e incasso previsto. Una sola per le emesse, anche più di una per le ricevute |
| `invoice_payments` | Incassi e note di credito applicate, con il movimento della banca da cui arrivano |
| `bank_accounts`, `bank_statements`, `bank_transactions` | Conti, estratti conto, movimenti |
| `bank_transfers` | Ricevute dei bonifici |
| `expense_categories`, `expense_category_rules` | Tipi di spesa e parole che li riconoscono |
| `recurring_expenses`, `recurring_expense_months` | Voci ricorrenti e scelte "Attiva" e "Già pagata" mese per mese |
| `planned_expenses` | Spese presunte |

- Gli IBAN sono cifrati; `iban_hash` (HMAC con la chiave dell'applicazione) serve a cercarli.
- I PDF di fatture e bonifici sono `Media` sul disco privato, scaricabili con lo stesso permesso del documento.

## Regole

**Incassi.** Una fattura emessa è incassata oppure no, sempre per intero. Si segna a mano oppure collegando un movimento. Una nota di credito riduce quanto resta da incassare. Eliminare un estratto conto riporta "da incassare" le sole fatture collegate ai suoi movimenti.

**Collegamento automatico.** Dopo ogni importazione una fattura diventa incassata da sola se la causale del bonifico cita il suo numero e l'importo torna. Più fatture citate insieme valgono se la somma coincide. Negli altri casi si sceglie "Collegato a" in Movimenti banca.

**Fatture ricevute.** Il bonifico che le paga si riconosce da fornitore e importo, oppure dal codice indicato.

**Bonifici.** Una ricevuta resta "in attesa", e conta tra le uscite previste, finché il movimento non compare in banca.

**Entrate e uscite.** Il primo mese parte dalla giacenza, i successivi dal saldo finale del precedente. Entrano voci ricorrenti attive e non pagate, spese presunte, bonifici in attesa e fatture alla data di incasso prevista. Le fatture scadute o senza scadenza restano fuori e un avviso ne dice numero e importo.

**Voci ricorrenti.** "Attiva" vale per il mese scelto e per i successivi, fino alla scelta seguente. "Già pagata" vale solo per quel mese.

**Costo dei ritardi.** "Perso" è l'inflazione dal giorno dopo la scadenza al pagamento o a oggi. "Mora" sono gli interessi di legge più 40 € per fattura. Le due cifre non si sommano. I tassi si modificano nella scheda; quelli iniziali vengono dal pacchetto e li conferma l'amministrazione.

**Analisi.** Medie sugli ultimi dodici mesi completi. I giri tra conti propri non sono incassi né costi; i fondi comuni sono un investimento.

## Importazioni

- **Fatture** (XML, ZIP, P7M): lette sul server, senza entità esterne e con limiti contro gli archivi malevoli. L'azienda si riconosce dalla partita IVA; alla prima importazione è l'unica presente in tutte le fatture. Integrazioni e autofatture (TD16–TD20) si saltano e il messaggio lo dice, per non contare due volte il costo.
- **Estratto conto** (CSV, XLS, XLSX, PDF Credem): prima si controlla, poi si importa. La pagina verifica i saldi, segna le righe già presenti e propone i collegamenti. Alla conferma il file viene riletto e si scrive solo se il contenuto è lo stesso.
- **Ricevute dei bonifici** (PDF): anche più file insieme o distinte con più bonifici, controllati uno alla volta.
- **PDF**: il browser estrae le parole con pdf.js, servito da `public/vendor/pdfjs`. Il server ricostruisce le tabelle in `App\Domain\Treasury\Pdf`. Nessun documento passa da servizi esterni. Le scansioni non si leggono.

## Copia dei dati

- Da "Dati azienda" si salva uno ZIP con tutto il modulo e gli allegati. Lo stesso file si ottiene con `php artisan fatturazione:copia {file}`.
- Si ricarica la copia di NEwizard (`.zip`) o quella del prototipo (`.json`, formato `newizard-fatturazione-1`). Sostituisce tutti i dati del modulo in una sola transazione. Per file oltre 60 MB c'è `php artisan fatturazione:ripristina {file}`.
- `php artisan fatturazione:import-prototype {file} [--dry-run]` importa la copia del prototipo a tabelle vuote e confronta numeri e totali.
- Le copie contengono IBAN e stipendi in chiaro: non entrano mai nel repository e si eliminano dal server dopo l'uso.

## Differenze dal pacchetto

Tutto il resto è stato confrontato scheda per scheda, con gli stessi dati, nei due programmi.

| Che cosa | Perché |
|---|---|
| Mancano "Nuova fattura" e "Simula invio" | Deciso il 28/12/2026 |
| Alcuni testi non citano più "Nuova fattura", il browser o il prototipo | Non sarebbero più veri |
| Le schede stanno in una seconda navbar, senza logo, titolo e sottotitolo del pacchetto | Chiesto il 29/12/2026: logo e titolo erano già nella navbar di NEwizard |
| La barra delle schede resta in alto mentre si scorre | Chiesto il 29/12/2026 |
| Emesse e Rubrica hanno una ricerca | Come sopra; elenchi lunghi |
| Ricevute: "Solo da pagare", cioè le fatture per cui non si trova un bonifico. Solo con `tesoreria.access` | Come sopra |
| Scadenze: dopo la spunta "Incassata" un messaggio permette di annullare. Rimette anche il legame con il movimento della banca, se nel frattempo nulla è cambiato | Come sopra; prima la spunta agiva senza conferma |
| Voci ricorrenti: "Salvato" accanto alla voce modificata | Come sopra |
| Movimenti banca: "Solo da collegare" e "Collega a" per le fatture citate nella causale. Se l'importo è diverso lo dice, ma il collegamento resta una scelta della persona | Come sopra |
| Le schede visibili dipendono dai permessi | Nel pacchetto tutti vedevano tutto |
| In rubrica "Impresa in NEwizard" è un elenco, non un testo libero | Collega il contatto all'impresa vera |
| La copia è uno ZIP; il `.json` del prototipo si può ancora ricaricare | Contiene anche gli allegati senza saturare la memoria |
| "Stampa" apre la finestra di stampa, da cui si salva il PDF | Nessuna libreria da scaricare |
| "Scarica PDF" compare solo se il PDF c'è | Nel pacchetto il pulsante dava errore |
| I giorni di pagamento usano la data della fattura citata, se è registrata | Il pacchetto la stimava dai numeri vicini |
| Un IBAN non valido non viene importato dal prototipo | L'IBAN è controllato prima di essere salvato |
| Prelievo soci: qualche centesimo di differenza | Arrotondamenti in centesimi interi |

### Limiti ripresi dal pacchetto

Una versione precedente del modulo li gestiva. Sono stati tolti per restare fedeli al pacchetto e si possono riaprire con il cliente:

- niente acconti: collegare 500 € a una fattura da 1.000 € la segna incassata per intero;
- una sola scadenza per fattura emessa: con più rate vale l'ultima;
- un solo tasso di mora, anche quando il ritardo attraversa due semestri.

## Collegamento agli altri moduli

Non sviluppato: serve una spec propria. Dal codice attuale risulta che:

- `works` ha `accounting_amount` e `company_id`, ma nessuna indicazione di fatturato o pagato;
- `decommissionings` ha `tot_ne` e il flag `pagata_ne`;
- `permessi_ente` ha `a_ne` e `pagato_ne`, ma non è collegato a un'impresa;
- `gbxes` ha `value` e quattro importi "pagato" distinti.

## Verifica

- Test unitari dei calcoli in `tests/Unit/Domain`, test di ogni scheda e dei permessi in `tests/Feature/Billing` e `tests/Feature/Treasury`. Solo dati inventati.
- I test del modulo passano anche su MySQL 8, migrazioni comprese.
- I PDF sono stati provati solo con documenti inventati che imitano quelli della banca. Prima dell'uso vanno provati almeno tre estratti conto e tre ricevute reali: i saldi devono tornare su tutti.

## Messa in produzione

1. Copia del database.
2. Conservare `APP_KEY`: senza, gli IBAN cifrati non si leggono più.
3. `php artisan migrate`: crea tabelle e permessi.
4. Limiti di caricamento di PHP adatti alle copie (`upload_max_filesize`, `post_max_size`).
5. Assegnare i permessi ai ruoli diversi da `admin`.
6. In "Dati azienda" ricaricare la copia `.json` del prototipo e leggere l'elenco "Da controllare".
