# Fatturazione, fase 1: piano di implementazione

> **Superato il 29/12/2026.** Il modulo ha ora le schermate del pacchetto del cliente: pagine, rotte e abbinamenti descritti qui non esistono più. Vale la [spec](../specs/2026-12-28-fatturazione-design.md).

> **For agentic workers:** eseguire un task alla volta, nell'ordine. I passi usano le caselle (`- [ ]`) per segnare l'avanzamento.

**Obiettivo:** registrare e importare le fatture emesse e ricevute, sapere cosa resta da incassare o da pagare e leggere il fatturato.

**Specifica:** [2026-12-28-fatturazione-design.md](../specs/2026-12-28-fatturazione-design.md)

**Architettura:** i calcoli stanno in classi pure in `app/Domain/Billing`. Un solo servizio, `InvoiceWriter`, scrive le fatture, sia dal form sia dall'importazione, così le regole non divergono. I componenti Livewire gestiscono solo stato, permessi e vista.

**Stack:** Laravel 12, Livewire 3, laravel-livewire-tables, spatie/laravel-permission, Maatwebsite Excel, PHPUnit. Nessuna dipendenza nuova e nessuna modifica a `app.js`.

**Non fa parte della fase 1:** banca, IBAN, permessi `tesoreria.*`, previsione di cassa, costo dei ritardi, migrazione dal prototipo.

## Regole valide per tutti i task

- Prima il test, poi il codice. Un task è finito quando passano i suoi test e l'intera suite.
- Lavorare su `main`, con un commit per task. Lo ZIP del pacchetto non va incluso.
- Importi: `decimal(12,2)` nel database, centesimi interi nei calcoli, mai somme di `float`.
- "Oggi" è la data in `Europe/Rome`, passata alle classi di dominio come parametro.
- Query compatibili con MySQL e SQLite, perché i test girano su SQLite in memoria.
- Testi dell'interfaccia in italiano. Dati di prova inventati.

---

### Task 0: ambiente e punto di partenza

Nella copia di lavoro mancano `vendor` e `node_modules`. `composer.json` fissa la piattaforma a PHP 8.3.12, mentre in locale c'è PHP 8.5.7: eventuali errori dovuti alla versione vanno distinti da quelli del modulo.

- [x] `composer install`
- [x] `php artisan test`. Risultato di partenza: 268 test, 1.170 asserzioni, 3 errori in `AdminerAccessTest` e `AdminerRoleAccessTest`. Dipendono da `ADMINER_ENABLED=false` nel `.env` locale, che disattiva la rotta: con `ADMINER_ENABLED=true` la suite va eseguita senza errori.

---

### Task 1: permessi

**File**
- Modificare: `app/Support/Authorization/PermissionCatalog.php`, `app/Models/User.php`
- Creare: `database/migrations/2026_12_29_100000_add_fatture_permissions.php`
- Test: `tests/Feature/Billing/BillingPermissionsTest.php`

- [x] Test: l'admin ha tutti i permessi `fatture.*`; i ruoli predefiniti non ne ricevono nessuno; `withImplied(['fatture.import'])` aggiunge `fatture.edit` e `fatture.access`.
- [x] Aggiungere le costanti `FATTURE_ACCESS`, `FATTURE_EDIT`, `FATTURE_IMPORT`, `FATTURE_DELETE`, `FATTURE_EXPORT`, il gruppo "Fatturazione" in `groups()` e le coppie in `implied()`.
- [x] Aggiungere a `User`: `canAccessInvoices()`, `canEditInvoices()`, `canImportInvoices()`. Come per gli altri moduli, ogni metodo richiede anche `fatture.access`.
- [x] Migrazione sul modello di `2026_11_12_120000_add_deco_import_permission.php`: `sync()` in `up()`, eliminazione dei soli permessi `fatture.*` in `down()`.

---

### Task 2: tabelle e modelli

**File**
- Creare: `database/migrations/2026_12_29_110000_create_billing_tables.php`
- Creare: `app/Models/BillingContact.php`, `Invoice.php`, `InvoiceDue.php`, `InvoicePayment.php`, `BillingSetting.php`
- Modificare: `app/Models/Company.php` (relazione `billingContacts`)
- Test: `tests/Feature/Billing/BillingModelsTest.php`

- [x] Creare le cinque tabelle della specifica, con questi vincoli:

| Relazione | Alla cancellazione |
|---|---|
| `billing_contacts.company_id` → `companies` | diventa null |
| `invoices.billing_contact_id` → `billing_contacts` | bloccata |
| `invoices.credited_invoice_id` → `invoices` | diventa null |
| `invoice_dues.invoice_id` → `invoices` | a cascata |
| `invoice_payments.invoice_due_id` → `invoice_dues` | a cascata |
| `invoice_payments.credit_note_id` → `invoices` | a cascata |
| `invoice_payments.user_id` → `users` | diventa null |

- [x] Indici su `invoices.issued_on`, `invoices.direction`, `invoice_dues.due_on`, `billing_contacts.vat_number`; indice unico su `invoices.dedupe_key`.
- [x] Modelli con costanti per direzioni e ruoli, cast `date` e `decimal:2`, relazioni e `media()` su `Invoice`.
- [x] Scope `InvoiceDue::open()`: rate il cui importo supera la somma dei pagamenti. Arrotondare a due decimali nella query, perché SQLite confronta numeri in virgola mobile.
- [x] `BillingSetting::current()` restituisce l'unica riga, creandola vuota se manca.
- [x] Test: relazioni, cascata, contatto con fatture non eliminabile, chiave duplicata rifiutata, `open()` con pagamenti parziali.

---

### Task 3: calcoli

**File**
- Creare in `app/Domain/Billing`: `Cents.php`, `DueSchedule.php`, `InvoiceBalance.php`, `InvoiceKey.php`, `VatCode.php`
- Test: `tests/Unit/Domain/Billing/` (un file per classe)

- [x] `Cents`: conversione tra decimali e centesimi interi, senza passare da moltiplicazioni di `float`.
- [x] `VatCode`: aliquote e codici natura del pacchetto (22, 10, 4, N6.3, N6.7, N2.2, N4), calcolo dell'IVA.
- [x] `DueSchedule`: scadenza a N giorni, a data libera o a rate. Nelle rate uguali i centesimi che avanzano vanno sull'ultima.
- [x] `InvoiceBalance`: residuo per rata e totale, stato (da incassare, parziale, incassata), scaduta sì o no, giorni di ritardo.
- [x] `InvoiceKey`: chiave per i duplicati. Ignora spazi e maiuscole nel numero.
  - Emesse: direzione, anno, natura, numero.
  - Ricevute: direzione, contatto, data, natura, numero.

Casi da coprire:

| Caso | Risultato atteso |
|---|---|
| Fattura da 1.000 €, incasso da 500 € | Residuo 500 €, stato parziale |
| 100 € in tre rate | 33,33 + 33,33 + 33,34 |
| Emessa il 31/01/2026, a 30 giorni | Scade il 02/03/2026 |
| Imponibile 1.000 €, IVA 22%, split payment | Totale 1.220 €, da incassare 1.000 € |
| Rata che scade oggi | Non scaduta |
| `135/A` e `135 / a`, stesso anno | Stessa chiave |
| Fattura e nota di credito con lo stesso numero | Chiavi diverse |

---

### Task 4: scrittura delle fatture

**File**
- Creare: `app/Services/Billing/InvoiceWriter.php`, `app/Services/Billing/InvoicePayments.php`
- Test: `tests/Feature/Billing/InvoiceWriterTest.php`, `tests/Feature/Billing/InvoicePaymentsTest.php`

- [x] `InvoiceWriter` crea e aggiorna fattura e rate in una transazione, calcola `dedupe_key` e copia nome e partita IVA della controparte. Se la chiave esiste già, restituisce un errore leggibile, anche quando a rifiutarla è il database.
- [x] Nota di credito: si collega alla fattura con lo stesso contatto e numero e ne riduce il residuo, partendo dalla rata più lontana. Non può ridurlo sotto zero; la parte non usata viene segnalata.
- [x] Se la fattura collegata non esiste ancora, resta il solo numero. Il collegamento avviene quando la fattura viene registrata.
- [x] Modifica: gli importi di una fattura importata da XML sono bloccati. Una rata non può scendere sotto quanto già pagato.
- [x] `InvoicePayments` registra e annulla i pagamenti manuali, bloccando la rata durante la scrittura. Rifiuta importi nulli, negativi o superiori al residuo e date future.
- [x] Test, oltre alle regole sopra: due incassi parziali che saldano la rata; eliminare una nota di credito ripristina il residuo.

---

### Task 5: rubrica e dati azienda

**File**
- Creare: `app/Policies/BillingContactPolicy.php`, `app/Livewire/BillingContactsTable.php`, `app/Livewire/BillingContactForm.php`, `app/Livewire/BillingSettingsForm.php`, `app/Rules/ItalianVatNumber.php`, `app/Http/Controllers/BillingController.php`
- Creare: viste in `resources/views/billing` e `resources/views/livewire`
- Modificare: `routes/web.php`
- Test: `tests/Feature/Billing/BillingContactsTest.php`

- [x] Rotte `/fatture/contatti` (`fatture.access`) e `/fatture/impostazioni` (`fatture.edit`).
- [x] Tabella con ricerca per nome e partita IVA, filtro per ruolo, impresa collegata.
- [x] Form in una finestra modale. L'impresa si sceglie da `Company` con `x-tom-select`.
- [x] Controlli: cifra di controllo della partita IVA, partita IVA non ripetuta, codice destinatario di 7 caratteri, CAP e provincia.
- [x] Un contatto con fatture non si elimina: il messaggio spiega perché.
- [x] Dati azienda: denominazione, partita IVA, codice fiscale.

---

### Task 6: elenco e registrazione manuale

**File**
- Creare: `app/Policies/InvoicePolicy.php`, `app/Livewire/InvoicesTable.php`, `app/Livewire/InvoiceForm.php`, `app/Http/Controllers/InvoiceController.php`
- Creare: `resources/views/invoices/` (`index`, `create`, `edit`, `invoices-table-actions`), `resources/views/livewire/invoice-form.blade.php`
- Modificare: `routes/web.php`, `resources/views/components/navbar.blade.php`
- Test: `tests/Feature/Billing/InvoiceAccessTest.php`, `tests/Feature/Billing/InvoiceFormTest.php`

- [x] Rotte `/fatture/table`, `/fatture/create`, `/fatture/edit/{invoice}` e `DELETE /fatture/delete/{invoice}`, con middleware e policy.
- [x] Tabella sul modello di `GbxTable`: numero, data, controparte, totale, residuo, stato, prossima scadenza, allegati, azioni. Filtri per direzione, periodo, stato e contatto. Le note di credito hanno importo negativo.
- [x] Form con i campi e i controlli della specifica. Totale, importo da incassare e scadenze si aggiornano durante la compilazione. Si può creare il contatto senza uscire dal form.
- [x] Eliminazione con conferma: indica quanti pagamenti verranno cancellati. Rimuove anche i file allegati, non solo le righe `media`.
- [x] Menu "Fatturazione" nella navbar, visibile con `fatture.access`. Contiene solo le pagine già disponibili.
- [x] Test: 403 senza permesso su ogni pagina e su ogni azione Livewire chiamata direttamente.

---

### Task 7: allegati

**File**
- Modificare: `app/Services/ChunkedMediaUploadService.php`, `app/Http/Controllers/MediaDownloadController.php`, `app/Livewire/InvoiceForm.php`
- Test: `tests/Feature/Billing/InvoiceMediaTest.php`

- [x] Contesto `invoice`, cartella `invoices_media`, in `CONTEXTS`, nel controllo sui modelli e nel `match` di `authorizeContext()`.
- [x] Caso `Invoice` in `MediaDownloadController::authorizeDownload()`, con l'autorizzazione `view`.
- [x] Caricamento nel form con `HandlesMediaUploads` e la vista parziale esistente.
- [x] Test: scarica chi ha `fatture.access`, 403 per gli altri; chi non può modificare non può caricare.

---

### Task 8: scadenzario

**File**
- Creare: `app/Livewire/InvoiceDuesTable.php`, `app/Livewire/InvoiceDuesSummary.php`, `app/Livewire/InvoicePaymentForm.php`, `app/Domain/Billing/DueCalendar.php`, viste collegate
- Modificare: `routes/web.php`, navbar
- Test: `tests/Feature/Billing/InvoiceDuesTest.php`, `tests/Unit/Domain/Billing/DueCalendarTest.php`

- [x] Rotta `/fatture/scadenze`. Si apre sulle fatture emesse da incassare; un filtro passa a quelle ricevute da pagare.
- [x] Riepilogo: scadute, in scadenza entro 30 giorni, più avanti, senza scadenza, totale.
- [x] Vista a elenco, una riga per rata: fattura, controparte, scadenza, giorni mancanti o di ritardo, residuo, incasso previsto.
- [x] Vista mese per mese con totale dell'anno e progressivo. Le scadute degli anni precedenti restano fuori dal totale e sono indicate a parte.
- [x] Con `fatture.edit`: modificare la data prevista, registrare un incasso anche parziale (proposti residuo e data di oggi), annullare un incasso manuale.
- [x] Test: una fattura in tre rate compare in tre mesi; un incasso parziale riduce il residuo e non chiude la rata.

---

### Task 9: importazione dall'Agenzia delle Entrate

**File**
- Creare in `app/Services/Billing`: `InvoiceFileExtractor.php`, `FatturaPaReader.php`, `InvoiceImport.php`
- Creare: `app/Livewire/InvoiceImportForm.php`, `resources/views/invoices/import.blade.php`, `resources/views/livewire/invoice-import-form.blade.php`
- Modificare: `routes/web.php`, navbar
- Test: `tests/Unit/Services/Billing/FatturaPaReaderTest.php`, `tests/Feature/Billing/InvoiceImportTest.php`
- File di prova: `tests/Fixtures/fatturapa/`

- [x] `InvoiceFileExtractor`: apre XML, ZIP e P7M. Limiti iniziali: 2.000 file, 20 MB per XML, 200 MB estratti in totale, due livelli di ZIP. Conta i byte estratti davvero, non quelli dichiarati dall'archivio. Ignora i file dei metadati.
- [x] P7M: se il contenuto non è binario, prima si decodifica il base64. Poi `openssl_cms_verify` con `OPENSSL_CMS_NOVERIFY | OPENSSL_CMS_BINARY` e `OPENSSL_ENCODING_DER`. Senza il flag `BINARY` la lettura fallisce su Windows. I file temporanei si eliminano sempre.
- [x] `FatturaPaReader`: rifiuta i documenti con `DOCTYPE`, usa `LIBXML_NONET`, ignora il prefisso dei namespace e gestisce più fatture nello stesso file. Ricava split payment, ritenute, rate, totale e fattura collegata.
- [x] `InvoiceImport::analyze()` non scrive nulla. Restituisce fatture nuove, già presenti, contatti nuovi, documenti non importati con il motivo, avvisi e un `hash` del piano.
- [x] `InvoiceImport::apply()` scrive tutto in una transazione tramite `InvoiceWriter`, elaborando le fatture prima delle note di credito.
- [x] Componente sul modello di `DecommissioningImport`: nello stato restano anteprima e hash, alla conferma i file vengono rianalizzati.
- [x] Senza partita IVA in "Dati azienda" l'importazione non parte e rimanda a quella pagina.

Casi da coprire:

- [x] fattura emessa, ricevuta, nota di credito, split payment, ritenuta, tre rate;
- [x] rate la cui somma non torna con il totale: avviso in anteprima;
- [x] stesso file importato due volte: nessun record nuovo;
- [x] fattura registrata a mano e poi importata: nessun doppione;
- [x] documento TD17, documento di un'altra azienda e file illeggibile: esclusi, con il motivo;
- [x] ZIP annidato, P7M binario e base64, archivio oltre i limiti, XML con entità esterne;
- [x] errore durante la scrittura: non resta nessun record parziale.

---

### Task 10: report del fatturato ed export

**File**
- Creare: `app/Domain/Billing/RevenueReport.php`, `app/Livewire/RevenueStats.php`, `app/Exports/InvoicesExport.php`, `resources/views/reports/revenue.blade.php`, `resources/views/livewire/revenue-stats.blade.php`
- Modificare: `routes/web.php`, navbar, `resources/views/invoices/index.blade.php`
- Test: `tests/Unit/Domain/Billing/RevenueReportTest.php`, `tests/Feature/Billing/RevenueStatsTest.php`, `tests/Feature/Billing/InvoicesExportTest.php`

- [x] Rotta `/reports/fatturato`, con scelta dell'anno.
- [x] Riepilogo: fatturato con e senza IVA, IVA, incassato. Le note di credito si sottraggono.
- [x] Grafico e tabella per mese, tabella per cliente. Il fatturato segue la data della fattura, l'incassato la data del pagamento. Le note di credito non contano come incasso.
- [x] Avvisi: mesi senza fatture emesse, numeri mancanti nella serie, incassi senza data.
- [x] Export Excel per periodo e direzione, con `fatture.export`.
- [x] ApexCharts caricato come in `operator-stats.blade.php`.

---

### Task 11: verifica finale

- [x] `php artisan test` completo, da confrontare con il risultato del task 0.
- [x] `php artisan migrate` e `migrate:rollback` su una copia MySQL, non solo su SQLite.
- [x] Prova nel browser, in tema chiaro e scuro: registrare una fattura in tre rate, incassarne una in parte, importare uno ZIP, scaricare un allegato.
- [ ] Prova con un file reale dell'Agenzia, caricato da chi è autorizzato e mai salvato nel repository.
- [ ] Controllare i limiti di caricamento del server: `upload_max_filesize`, `post_max_size` e il limite del web server.
- [x] Rileggere la specifica e segnare le differenze introdotte durante lo sviluppo.

## Rilascio

1. Backup del database.
2. Pubblicare il codice ed eseguire `php artisan migrate`. Aggiunge tabelle e permessi, senza toccare dati esistenti.
3. Compilare "Dati azienda".
4. Assegnare i permessi "Fatturazione" ai ruoli. Il ruolo `admin` li riceve da solo.

Dopo che sono state inserite fatture, il rollback cancella i dati del modulo: in quel caso si corregge con una nuova migrazione.
