# Fatturazione, fasi 2–4: piano

> **Superato il 29/12/2026.** Il modulo ha ora le schermate del pacchetto del cliente: pagine, rotte e abbinamenti descritti qui non esistono più. Vale la [spec](../specs/2026-12-28-fatturazione-design.md).

Spec: [2026-12-28-fatturazione-design.md](../specs/2026-12-28-fatturazione-design.md). Fase 1: [piano](2026-12-28-fatturazione-fase-1.md), completata.
Si lavora su `main`, un commit per gruppo di task, con i test nello stesso commit.

## Scelte comuni

- Codice in `App\Domain\Treasury` (calcoli puri, centesimi interi, data odierna come parametro), `App\Services\Treasury` (lettura file e scritture), componenti Livewire e viste in `treasury/`.
- `User::canViewTreasury()`, `canEditTreasury()`, `canViewOwnersWithdrawal()` richiedono sempre anche `fatture.access`.
- IBAN: colonna `text` con cast `encrypted` e `iban_hash` (HMAC con la chiave dell'applicazione), scritti insieme da un trait. `$hidden` sul modello, così non finiscono in una serializzazione.
- Un movimento in entrata si abbina alle fatture emesse, uno in uscita alle ricevute, alle voci ricorrenti o alle spese presunte.
- Le note scritte dalla banca (descrizioni dei movimenti) non compaiono mai nelle pagine con il solo permesso `fatture.access`.

## Fase 2: banca

- [x] **2.1 Permessi** `tesoreria.access`, `tesoreria.edit`, `tesoreria.soci` + migrazione con `sync()`.
- [x] **2.2 Tabelle e modelli**: conti, estratti conto, movimenti, bonifici, categorie e regole (con le categorie del prototipo come punto di partenza), IBAN in rubrica, `invoice_payments.bank_transaction_id` in cascata.
- [x] **2.3 Lettura degli estratti conto**: CSV (codifiche e separatori), XLS, XLSX e HTML rinominato `.xls`; riconoscimento o scelta manuale delle colonne; saldi iniziale e finale.
- [x] **2.4 Importazione**: anteprima, quadratura, duplicati contando le ripetizioni, forzatura, categorie, giri tra conti propri.
- [x] **2.5 Abbinamenti**: proposte forti e deboli, conferma, abbinamento a mano anche parziale, annullamento.
- [x] **2.6 Pagine**: movimenti, importazione, bonifici con PDF, impostazioni (conti, categorie, regole), IBAN in rubrica.

## Fase 3: previsione di cassa

- [x] **3.1 Tabelle**: voci ricorrenti, mesi, spese presunte.
- [x] **3.2 Calcolo** `CashForecast`: quattro mesi concatenati, scadute senza data fuori dal saldo, primo giorno sotto zero.
- [x] **3.3 Pagina** `/tesoreria/previsione` con gestione di voci e spese; collegamento dei movimenti in uscita.
- [x] **3.4 Comando** `fatturazione:import-prototype {file} {--dry-run}`.

## Fase 4: analisi

- [x] **4.1 Costo dei ritardi**: tassi di mora per periodo, inflazione, 40 € per fattura; riepilogo nello scadenzario.
- [x] **4.2 Costi, medie, autonomia, giorni di incasso**: `/reports/tesoreria`.
- [x] **4.3 Prelievo soci**: `/reports/prelievo-soci` con `tesoreria.soci`.

## Verifica

- Test unitari per ogni classe di `Domain\Treasury`, feature per accessi, importazioni, abbinamenti e comando.
- I sei casi "che il pacchetto sbaglia" della spec hanno un test con nome riconoscibile.
- Suite completa e controllo nel browser delle pagine nuove con dati inventati.

## Fuori da questo piano

- Lettura dei PDF Credem, analisi per nome, stampa, copia dei dati e guida: aggiunte il 29/12/2026, descritte nella spec. Manca la prova dei PDF su campioni reali.
- Fase 5 (collegamento a lavorazioni e decommissioning): richiede una spec propria.
