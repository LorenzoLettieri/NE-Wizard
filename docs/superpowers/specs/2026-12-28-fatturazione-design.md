# Modulo Fatturazione: design

Stato: approvata il 28/12/2026; fasi 1–4 sviluppate su `main`, con le [differenze](#differenze-dalla-spec) indicate in fondo. Il 29/12/2026 è stata chiesta la parità di funzioni con il pacchetto: aggiunti lettura dei PDF, analisi per nome, stampa, copia dei dati e guida. Restano la prova dei PDF su file reali e la fase 5. Le decisioni ancora aperte sono nella sezione [Decisioni](#decisioni).

## Obiettivo

Portare in NEwizard le funzioni del pacchetto `newizard-fatturazione` (fatture, scadenze, banca, previsione di cassa, analisi), riscritte con gli strumenti già in uso nel progetto: tabelle relazionali, Livewire, permessi del catalogo, allegati `Media`.

Il pacchetto resta un riferimento funzionale: non viene installato e il suo codice non viene copiato. È una pagina HTML/JavaScript che salva tutto in un solo documento JSON.

A lavoro finito, chi si occupa dell'amministrazione può:

- importare le fatture dal file dell'Agenzia delle Entrate e registrare quelle fatte con il gestionale;
- sapere chi deve pagare, quanto e da quanti giorni è in ritardo, anche con rate e pagamenti parziali;
- importare l'estratto conto e abbinare i movimenti alle fatture;
- prevedere il saldo del conto fino a tre mesi avanti;
- leggere fatturato, incassi e costi per periodo.

### Fuori ambito

- Emissione di fatture: composizione, numerazione, XML FatturaPA e invio all'Agenzia delle Entrate. Restano nel gestionale.
- Collegamento diretto alla banca o al cassetto fiscale.
- Contabilità ufficiale, bilancio, registri IVA.

## Decisioni

### Confermate

- **Niente "Nuova fattura" e "Simula invio"** (28/12/2026). Nel pacchetto erano una prova. Le fatture si emettono con il gestionale e in NEwizard si registrano a mano o si importano dall'XML. Emetterle da NEwizard richiederebbe righe, numerazione, XML validato e un intermediario: sarebbe una spec separata.
- **Parità di funzioni con il pacchetto** (29/12/2026), tranne "Nuova fattura" e "Simula invio". Le fatture continuano a diventare pagate solo dopo una conferma.
- **Permessi normali del catalogo, admin compreso** (28/12/2026). Il ruolo `admin` riceve in automatico anche i permessi `tesoreria.*`, quindi vede movimenti bancari, stipendi e prelievo soci.

### Da confermare

La spec è scritta assumendo la colonna "Scelta adottata". Nessuna blocca la fase 1: ognuna va chiusa prima della fase che riguarda.

| # | Domanda | Scelta adottata | Se cambia |
|---|---|---|---|
| 1 | Il prototipo contiene già dati veri? | Sì: serve il comando di importazione | Il comando non si sviluppa |
| 2 | Quando si collegano le fatture a lavorazioni e decommissioning? | Nella fase 5; il legame contatto–impresa nasce subito | La fase 5 si anticipa dopo la 1 |
| 3 | Serve leggere i PDF Credem? | Sì, sviluppata; va ancora provata su file reali | Restano CSV ed Excel, i PDF si allegano soltanto |

## Permessi

Due gruppi nuovi in `App\Support\Authorization\PermissionCatalog`.

| Permesso | Consente | Implica |
|---|---|---|
| `fatture.access` | Fatture, scadenzario, rubrica, report del fatturato | |
| `fatture.edit` | Creare e modificare fatture e contatti, registrare incassi a mano | `fatture.access` |
| `fatture.import` | Importare XML, ZIP e P7M | `fatture.edit` |
| `fatture.delete` | Eliminare fatture e contatti | `fatture.access` |
| `fatture.export` | Export Excel | `fatture.access` |
| `tesoreria.access` | Movimenti, bonifici, IBAN, previsione di cassa, analisi dei costi | `fatture.access` |
| `tesoreria.edit` | Importare estratti conto, abbinare, gestire voci ricorrenti e spese presunte | `tesoreria.access` |
| `tesoreria.soci` | Simulazione del prelievo soci | `tesoreria.access` |

I movimenti bancari mostrano gli stipendi: per questo sono sotto `tesoreria.access` e non sotto `fatture.access`. Così si può far lavorare qualcuno sulle fatture senza mostrargli la banca.

La copia dei dati contiene tutto il modulo, stipendi e IBAN compresi: per salvarla o ricaricarla servono tutti i permessi `fatture.*` e `tesoreria.*` (`User::canBackupBilling()`).

Il ruolo `admin` li riceve tutti con `PermissionCatalog::sync()`, come ogni permesso non personale. Gli altri ruoli li ricevono dalla gestione ruoli.

### Regole di accesso

- Ogni componente Livewire usa `AuthorizesComponentAccess`; `User` espone metodi come `canViewTreasury()`.
- Ogni modello esposto ha una policy. Le rotte hanno il middleware `permission:`.
- I dati che l'utente non può vedere non entrano nello stato Livewire né negli export (`RedactsColumns`).
- La migrazione che introduce i permessi chiama `PermissionCatalog::sync()`, come quella di `deco.import`.

## Modello dati

Nomi in inglese come nel resto del codice, etichette in italiano. Importi in `decimal(12,2)`; i calcoli in `app/Domain` lavorano in centesimi interi per evitare errori di arrotondamento.

### Fase 1

**`billing_contacts`**: `name`, `role` (cliente, fornitore, entrambi, altro), `vat_number`, `tax_code`, indirizzo, `sdi_code`, `pec`, `phone`, `notes`, `company_id` nullable.

- `company_id` collega il contatto all'impresa di NEwizard. Nel pacchetto era un testo libero.
- `companies` non cambia: contiene solo il nome ed è usata da tutti i moduli.

**`invoices`**: emesse e ricevute in una sola tabella.

- `direction` (emessa, ricevuta), `document_type`, `number`, `issued_on`, `billing_contact_id`
- `counterparty_name`, `counterparty_vat`: dati al momento della fattura, non cambiano con la rubrica
- `taxable_amount`, `vat_amount` nullable; `total_amount`; `payable_amount`, cioè il totale meno split payment e ritenute
- `vat_code`, `split_payment`, `description`, `source` (xml, manuale, prototipo), `source_file`
- `credited_invoice_id` e `credited_invoice_number` per le note di credito
- `dedupe_key` unica: applica le regole sui duplicati anche se due persone salvano insieme

**`invoice_dues`**: una riga per rata, con `invoice_id`, `due_on` nullable, `expected_on` nullable, `amount`. La somma delle rate è uguale a `payable_amount`. Le note di credito non hanno rate.

**`invoice_payments`**: incassi e pagamenti, anche parziali.

- `invoice_due_id`, `amount`, `paid_on` nullable (vuoto solo per dati storici senza data)
- `source` (manuale, nota_credito; dalla fase 2 anche banca), `credit_note_id` nullable, `user_id`
- `bank_transaction_id` nullable, aggiunto in fase 2 insieme a `bank_transactions`

**`billing_settings`**: una riga, con denominazione, partita IVA e codice fiscale dell'azienda. Servono a distinguere fatture emesse e ricevute.

### Fase 2

- **`billing_contacts`** riceve `iban`, con cast `encrypted`, e `iban_hash`, HMAC con la chiave dell'applicazione, per cercare un IBAN uguale. Si vede solo con `tesoreria.access`, che nasce in questa fase.
- **`bank_accounts`**: `name`, `iban`, `iban_hash`. Il pacchetto prevedeva un solo conto.
- **`bank_statements`**: `bank_account_id`, `file_name`, periodo, saldo iniziale e finale, `user_id`.
- **`bank_transactions`**: `bank_account_id`, `bank_statement_id`, `booked_on`, `description`, `amount` con segno, `expense_category_id` nullable, `is_internal_transfer`.
- **`bank_transfers`**: ricevute dei bonifici, con contatto, `iban`, `amount`, `ordered_on`, `reference`, `description`, `bank_status`, `count_in_forecast`, `bank_transaction_id` nullable.
- **`expense_categories`** e **`expense_category_rules`**: categorie con `is_fixed_cost` e `is_investment`; regole ordinate del tipo "la descrizione contiene". Sostituiscono le regole scritte nel codice del pacchetto.

### Fase 3

- **`recurring_expenses`**: `name`, `amount`, `day_of_month`, `active_from`, `active_until` nullable.
- **`recurring_expense_months`**: `recurring_expense_id`, `month`, `skipped`, `paid`, `bank_transaction_id` nullable. Unica per voce e mese.
- **`planned_expenses`**: `description`, `amount`, `planned_on`, `is_counted`, `bank_transaction_id` nullable.

### Fase 4

- **`late_interest_rates`**: `valid_from`, `rate`. Il tasso di mora cambia ogni semestre.
- `billing_settings` riceve tasso di inflazione e parametri del prelievo soci.

### Allegati

I PDF usano `Media` e il caricamento a blocchi esistente. Per `Invoice` e `BankTransfer` servono:

- due contesti nuovi in `ChunkedMediaUploadService::CONTEXTS` e in `authorizeContext()`;
- due casi in `MediaDownloadController::authorizeDownload()`, che oggi rifiuta ogni modello non elencato.

## Regole di calcolo

Le classi stanno in `app/Domain/Billing`, non leggono la richiesta HTTP e ricevono la data odierna come parametro. "Oggi" si calcola in `Europe/Rome`, perché l'applicazione lavora in UTC.

### Stato di una fattura

Non viene salvato: si ricava dalle rate.

- Residuo di una rata = importo meno pagamenti.
- La fattura è *incassata* se il residuo totale è zero, *parziale* se c'è almeno un pagamento, altrimenti *da incassare*.
- È *scaduta* se una rata con residuo ha `due_on` precedente a oggi.
- Una nota di credito riduce il residuo con un pagamento di tipo `nota_credito`, proposto sulla rata con scadenza più lontana e modificabile.
- Un pagamento non può superare il residuo della rata. L'eccedenza di un movimento resta visibile come "non abbinata".

### Costo dei ritardi

Si calcola su ogni rata, giorno dopo giorno sul residuo, dal giorno dopo la scadenza al pagamento o a oggi.

- Perdita per inflazione = residuo × tasso × giorni / 365.
- Mora = stessa formula, spezzando il periodo a ogni cambio di `late_interest_rates`.
- 40 € fissi una volta per fattura, nell'anno in cui inizia il ritardo.
- Le due cifre non si sommano. Si escludono, dichiarandone il numero, i pagamenti senza data.
- Se manca un tasso valido la mora non si calcola e la pagina lo segnala.

Il pacchetto parte da 5,4% di inflazione e 10,4% di mora, dichiarata valida fino al 31/12/2026. Questi valori non sono stati verificati: li inserisce e conferma l'amministrazione.

### Previsione di cassa

Mese corrente più tre. Il primo parte dal saldo del conto, i successivi dal saldo finale del mese precedente.

1. Voci ricorrenti attive, non saltate e non pagate. Se il giorno è già passato, contano oggi.
2. Rate da incassare con residuo, alla data `expected_on` o, se manca, `due_on`.
3. Spese presunte con `is_counted` e senza movimento collegato.
4. Bonifici in attesa con `count_in_forecast`.

Le rate già scadute senza una data prevista futura **non** entrano nel saldo: un avviso ne mostra numero e importo, come per quelle senza scadenza. La pagina segnala anche il primo giorno in cui il saldo va sotto zero.

Per le voci ricorrenti "Salta questo mese" e "Termina da questo mese" sono due azioni distinte.

### Saldo del conto

Ultimo saldo certo di un estratto conto più i movimenti successivi. Se non c'è, si usa un saldo inserito a mano con la sua data. Senza nessuno dei due la previsione non mostra un totale.

### Medie, autonomia e giorni di incasso

- Medie sugli ultimi 12 mesi caricati, esclusi i mesi incompleti ai due estremi: l'ultimo se i movimenti finiscono prima del 25, il primo se iniziano dopo il 7.
- Giri tra conti propri e investimenti non sono né incassi né costi.
- Autonomia in giorni = saldo / costo medio mensile × 30,4, su tutti i costi e sui soli costi fissi.
- Giorni di incasso = data del pagamento meno data della fattura, solo da abbinamenti reali. Non si riprendono le stime del pacchetto basate sui numeri di fattura vicini.
- Con meno di 6 mesi di dati compare un avviso di scarsa affidabilità.

### Prelievo soci

Dato `N` = prelievo netto annuo per tutti i soci, `r` = ritenuta, `t` = IRES e IRAP, `R` = riserva legale ancora da versare:

- dividendi lordi `D = N / (1 - r)`
- riserva `A = min(D / 0,8 × 0,2; R)`
- utile necessario prima delle imposte `P = (D + A) / (1 - t)`

Entrate mensili necessarie = entrate attuali + (`P` / 12 − avanzo attuale) × (1 + IVA). L'avanzo attuale è la differenza tra entrate e uscite medie mensili. Le aliquote sono parametri modificabili. La pagina dichiara che è una stima da confermare con il commercialista.

## Registrazione manuale di una fattura

Serve per le fatture già fatte con il gestionale e per quelle dei fornitori non ancora importate.

- Campi: direzione, tipo (fattura o nota di credito), numero, data, contatto, imponibile, IVA, split payment, scadenze, causale, PDF facoltativo.
- Il numero è quello del documento: NEwizard non lo assegna mai.
- Le scadenze si scelgono a 30, 60, 90, 120, 150 o 180 giorni, a data libera oppure divise in più rate.
- Il totale si aggiorna durante la compilazione, per confrontarlo con quello del documento.
- Controlli sul server: importo positivo, data non futura, scadenza non precedente alla data, fattura collegata per le note di credito, split payment non ammesso con IVA a 0%.
- Valgono le stesse regole sui duplicati dell'importazione: importare in seguito l'XML della stessa fattura non ne crea una seconda.

## Importazioni

Tutte seguono il modello di `DecommissioningImport`: carica, analizza senza scrivere, mostra l'anteprima, conferma. Alla conferma il file viene rianalizzato e si applica solo se il piano non è cambiato. La scrittura è in un'unica transazione.

### Fatture (XML, ZIP, P7M)

- Lettura lato server, senza risorse esterne né entità XML.
- I P7M si aprono con l'estensione `openssl` di PHP, senza librerie nuove (prova fatta su file DER e base64). La firma non viene convalidata: si estrae solo l'XML.
- Limiti su numero di file, dimensione estratta e livelli di ZIP annidati, contro archivi creati per saturare il server.
- La direzione si ricava dalla partita IVA in `billing_settings`. Se nessuna delle parti è la nostra azienda, il documento è scartato e segnalato.
- Una fattura con più scadenze genera più rate. Se gli importi non tornano con il totale, l'anteprima lo segnala.
- Si importano fatture, parcelle, acconti, note di credito e di debito, fatture differite. Integrazioni e autofatture (TD16–TD20) compaiono come "non importate", per non contare due volte lo stesso costo.
- Duplicati delle emesse: stesso numero, anno e natura (fattura o nota di credito). Delle ricevute: stesso fornitore, numero, data e natura.
- I contatti si cercano per partita IVA, poi codice fiscale, poi nome. Quelli nuovi si vedono in anteprima.

### Estratto conto (CSV, XLS, XLSX)

- Lettura con PhpSpreadsheet, già presente. Non si usa SheetJS del pacchetto, che ha vulnerabilità note.
- Riconoscimento delle colonne data, descrizione, dare/avere oppure importo con segno, saldo. Se è incerto, l'utente le indica.
- Verifica: saldo iniziale più movimenti deve dare il saldo finale. Se non torna o mancano i saldi, l'anteprima lo dice.
- Un movimento è un probabile duplicato se conto, data e importo coincidono, contando le ripetizioni. La descrizione non conta, perché la banca la riscrive. L'utente può forzare l'importazione.

### PDF Credem

- Il browser estrae le parole con la loro posizione usando pdf.js, servito da `public/vendor/pdfjs`. Il PDF non passa da servizi esterni.
- Il server ricostruisce righe e colonne in `App\Domain\Treasury\Pdf`, senza librerie nuove, e tratta il testo ricevuto come qualsiasi altro input non fidato.
- **Estratto conto:** anche più estratti nello stesso file, ognuno con la verifica dei saldi. L'anteprima segnala conti che non tornano, estratti mancanti e mesi con le sole contabili; ogni riga si può saltare o cambiare di segno.
- **Ricevute dei bonifici:** anche più PDF insieme o distinte con più bonifici. I dati si controllano prima di salvare e il PDF resta allegato. Un IBAN diverso da quello in rubrica si aggiorna solo con una spunta.
- Le scansioni non si leggono: la pagina lo dice e il bonifico si può compilare a mano.

La lettura è stata provata solo con PDF inventati che imitano quelli della banca. Prima dell'uso vanno provati almeno tre estratti conto e tre ricevute reali: i saldi devono tornare su tutti.

## Copia dei dati

- Dalle impostazioni o con `php artisan fatturazione:copia {file}`: uno ZIP con tutte le tabelle del modulo e gli allegati.
- Il ripristino mostra prima il confronto tra i dati attuali e quelli della copia, chiede di scrivere una parola di conferma e sostituisce tutto in una sola transazione.
- Gli IBAN nel file sono in chiaro, così la copia si ricarica anche con un'altra `APP_KEY`. Il file va conservato in un posto sicuro.
- Dalla pagina si caricano copie fino a 60 MB; quelle più grandi con `php artisan fatturazione:ripristina {file}`.

## Abbinamenti

Il sistema propone, l'utente conferma. Nessuna fattura diventa pagata senza una conferma.

- **Proposta forte, già selezionata:** la causale cita uno o più numeri di fattura, il cliente è compatibile e la somma dei residui è uguale all'importo.
- **Proposta debole, da selezionare:** un solo residuo con lo stesso importo.
- Un movimento può coprire più rate, e una rata può essere coperta da più movimenti.
- Il riconoscimento dei numeri non è legato al formato `135/A`: confronta la causale con i numeri delle fatture aperte.
- Bonifico e movimento: stesso importo e data tra −3 e +7 giorni; in seconda battuta stesso importo e beneficiario entro 45 giorni.
- Eliminare un estratto conto elimina i suoi movimenti e i soli pagamenti che ne derivano. Quelli registrati a mano restano.

## Pagine

Nuovo menu "Fatturazione" nella navbar, visibile in base ai permessi. Le 13 schede del pacchetto diventano:

| Pagina | Rotta | Permesso |
|---|---|---|
| Fatture emesse e ricevute | `/fatture/table` | `fatture.access` |
| Registra o modifica una fattura | `/fatture/create`, `/fatture/edit/{id}` | `fatture.edit` |
| Importa fatture | `/fatture/import` | `fatture.import` |
| Scadenzario e costo dei ritardi | `/fatture/scadenze` | `fatture.access` |
| Rubrica | `/fatture/contatti` | `fatture.access` |
| Report fatturato | `/reports/fatturato` | `fatture.access` |
| Clienti, fornitori, spese e bonifici per nome | `/reports/clienti-fornitori` | `tesoreria.access` |
| Guida con ricerca | `/fatture/guida` | `fatture.access` |
| Copia dei dati | nelle impostazioni, `/fatture/copia` | tutti quelli del modulo |
| Movimenti e abbinamenti | `/tesoreria/movimenti` | `tesoreria.access` |
| Importa estratto conto | `/tesoreria/import` | `tesoreria.edit` |
| Bonifici | `/tesoreria/bonifici` | `tesoreria.access` |
| Leggi le ricevute dei bonifici | `/tesoreria/bonifici/import` | `tesoreria.edit` |
| Previsione di cassa | `/tesoreria/previsione` | `tesoreria.access` |
| Report costi e autonomia | `/reports/tesoreria` | `tesoreria.access` |
| Prelievo soci | `/reports/prelievo-soci` | `tesoreria.soci` |

- Elenchi con `DataTableComponent`, con le stesse impostazioni di `GbxTable` (intestazione fissa, colonna azioni, filtri).
- Grafici con ApexCharts, come nel Report Operatori.
- Dati azienda, categorie e tassi stanno in una pagina impostazioni del modulo, con permesso `tesoreria.edit`. In fase 1 i dati azienda si modificano con `fatture.edit`.
- Al posto dei PDF generati nel browser: export Excel e pulsante Stampa, da cui si salva anche in PDF. Nessuna libreria nuova.

## Migrazione dal prototipo

```bash
php artisan fatturazione:import-prototype {file} {--dry-run}
```

Legge la copia `.json` (formato `newizard-fatturazione-1`), scrive in transazione e rifiuta di partire se le tabelle del modulo contengono già dati. `--dry-run` stampa solo il riepilogo. Richiede le tabelle delle fasi 1–3, quindi si esegue dopo la fase 3.

| Origine | Destinazione | Note |
|---|---|---|
| `rub`, `az` | `billing_contacts`, `billing_settings` | L'impresa scritta a testo si collega solo se il nome coincide; il resto è elencato |
| `em`, `ri` | `invoices`, `invoice_dues` | Le emesse create in "Nuova fattura" sono prove: saltate ed elencate |
| `cs.man` | `invoices` | Senza imponibile: escluse dal fatturato, con avviso |
| `bk` | `bank_statements`, `bank_transactions` | I collegamenti diventano `invoice_payments` |
| `bon` e PDF | `bank_transfers`, `media` | |
| `cs.voci`, `cs.fl`, `cs.pg` | `recurring_expenses`, `recurring_expense_months` | Lo stato "attiva" si propaga ai mesi successivi: va ricostruito mese per mese |
| `prog` | `planned_expenses` | |

Una fattura segnata incassata senza movimento diventa un pagamento manuale senza data. Alla fine il comando confronta numero di record e totali con l'origine.

Il file contiene IBAN e stipendi: si carica sul server da chi è autorizzato, si elimina dopo l'importazione e non entra mai nel repository. Anche lo ZIP del pacchetto resta fuori dai commit.

## Fasi

Ogni fase è rilasciabile da sola e ha un piano in `docs/superpowers/plans`.

1. **Fatture:** permessi, rubrica, fatture, rate, pagamenti manuali, import XML, scadenzario, allegati, report fatturato.
2. **Banca:** conti, import CSV/Excel, abbinamenti, bonifici, categorie. In parallelo la prova sui PDF.
3. **Previsione di cassa:** voci ricorrenti, spese presunte, previsione, migrazione dal prototipo.
4. **Analisi:** costo dei ritardi, costi, medie, autonomia, prelievo soci.
5. **Collegamento ai moduli:** "da fatturare" per impresa.

### Vincoli noti per la fase 5

Servirà una spec propria. Dal codice attuale risulta che:

- `works` ha `accounting_amount` e `company_id`, ma nessuna indicazione di fatturato o pagato;
- `decommissionings` ha `tot_ne` e il flag `pagata_ne`;
- `permessi_ente` ha `a_ne` e `pagato_ne`, ma non è collegato a un'impresa;
- `gbxes` ha `value` e quattro importi "pagato" distinti.

Andrà deciso se `pagata_ne` e `pagato_ne` restano manuali o derivano dalla fattura.

## Test

PHPUnit, con i test eseguiti da `php artisan test`.

- **Unit in `tests/Unit/Domain/Billing`:** stato e residui, costo dei ritardi, previsione, medie, prelievo soci. Date fisse e casi al centesimo.
- **Feature:** accesso a ogni pagina per ruolo, azioni Livewire chiamate senza permesso, dati riservati assenti da stato ed export, importazioni con file corretti, malformati e duplicati, download degli allegati.
- **Migrazione:** una copia JSON inventata che copra ogni riga della tabella di corrispondenza.
- File di esempio solo con dati inventati.

### Casi che il pacchetto sbaglia

Ognuno ha un test dedicato:

- [x] un bonifico da 500 € su una fattura da 1.000 € lascia 500 € di residuo;
- [x] una fattura in tre rate compare in tre mesi diversi;
- [x] saltare una voce ricorrente a marzo non la toglie da aprile;
- [x] eliminare un estratto conto non annulla gli incassi registrati a mano;
- [x] la mora a cavallo di due semestri usa entrambi i tassi;
- [x] due utenti che modificano fatture diverse non si bloccano a vicenda.

## Criteri di accettazione

- Un utente con i soli permessi `fatture.*` non riceve movimenti, IBAN o stipendi in nessuna risposta.
- Un admin accede a tutte le pagine del modulo; un ruolo senza permessi `tesoreria.*` riceve 403 su quelle pagine.
- Reimportare lo stesso file di fatture o di movimenti non crea nuovi record.
- Con un estratto conto completo, il saldo calcolato coincide con quello della banca.
- Dopo la migrazione, i totali coincidono con quelli del prototipo, salvo le differenze elencate dal comando.
- Tutti i test esistenti passano senza modifiche.

## Rischi

| Rischio | Contromisura |
|---|---|
| Formati bancari diversi dal previsto | Scelta manuale delle colonne, verifica dei saldi, prova su file reali |
| Copia dei dati letta da estranei | Permessi di tutto il modulo per crearla, avviso nella pagina |
| Perdita di `APP_KEY`: gli IBAN cifrati diventano illeggibili | Conservare la chiave insieme alla procedura di backup, ma separata dai dati |
| Numeri presi per contabilità ufficiale | Avvisi nelle pagine di stima e nei report |
| Tassi di mora non aggiornati | Avviso quando l'ultimo tasso inserito ha più di sei mesi |

## Differenze dalla spec

Scelte fatte durante lo sviluppo:

- `invoices` ha anche `withholding_amount` (ritenuta) e `credited_invoice_date`: lo stesso numero di fattura può tornare ogni anno.
- La parte non usata di una nota di credito si può applicare a un'altra rata dello stesso contatto, dallo scadenzario.
- `bank_accounts` ha un saldo scritto a mano con la sua data; `bank_statements` ha `closing_on`, la data del saldo finale.
- L'IBAN della rubrica si vede con `tesoreria.access` ma si modifica solo con `tesoreria.edit`.
- Le classi di calcolo della banca stanno in `app/Domain/Treasury`, quelle delle fatture in `app/Domain/Billing`.
- Un movimento in uscita si collega anche a una voce ricorrente o a una spesa presunta, con proposta quando importo e periodo indicano una sola spesa.
- La previsione segnala le fatture ricevute da pagare, ma non le sottrae: spesso sono già tra le voci ricorrenti e si conterebbero due volte.
- I tassi di inflazione e di mora partono vuoti: finché mancano, la pagina lo dice e non calcola.
- Il prelievo soci mostra anche quanto si può prelevare subito e alla fine dei mesi previsti, e il confronto con e senza tasse.
- Il report fatturato mostra i costi dell'anno accanto al fatturato, ma solo a chi ha `tesoreria.access`.
- La previsione avvisa quando una spesa o un bonifico in attesa sembra già uscito dal conto, perché verrebbe contato due volte.
- Da un estratto conto in PDF si aggiungono in rubrica solo i contatti nuovi: l'IBAN di quelli esistenti si aggiorna dalle ricevute.
- La migrazione dal prototipo non inventa collegamenti: una fattura segnata saldata con un movimento più piccolo resta aperta per la differenza, ed è elencata.
