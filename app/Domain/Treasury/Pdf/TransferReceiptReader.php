<?php

namespace App\Domain\Treasury\Pdf;

use App\Domain\Treasury\StatementValue;
use App\Support\Billing\Iban;

/**
 * Ricevuta di un bonifico di una banca qualunque: cerca le etichette (beneficiario, IBAN, importo, data,
 * causale, CRO) e il valore scritto accanto o sotto. Quello che non trova resta vuoto e lo completa l'utente.
 */
final class TransferReceiptReader
{
    /** Un testo che inizia così è un'altra etichetta, non il valore di quella precedente */
    private const LABEL = '/^(ordinante|beneficiari[oa]|iban|importo|ammontare|causale|data|cro\b|trn\b|bic\b|swift|banca|divisa|valuta|indirizzo|stato|commission|spese|conto|c\/c|riferiment|descrizione|tipo|nome|cognome|intestat|intestaz|ragione|denominaz|a favore|codice|totale|numero|n\.|rapporto|filiale|esito|urgente|paese|citt|motivo|a carico)/iu';

    /** @param  list<list<PdfWord>>  $rows  celle di ogni riga */
    private function __construct(private readonly array $rows) {}

    /** @return list<ReceiptDraft>  più di uno solo per una distinta */
    public static function read(PdfDocument $document): array
    {
        $slip = PaymentSlipReader::read($document);

        if ($slip !== null && $slip !== []) {
            return $slip;
        }

        return [(new self(array_map(self::cells(...), $document->lines)))->draft()];
    }

    private function draft(): ReceiptDraft
    {
        $reference = explode(' ', $this->value('/^(cro\s*\/\s*trn|trn\s*\/\s*cro|cro|trn|codice riferimento)/i'))[0];

        return new ReceiptDraft(
            beneficiary: mb_substr($this->beneficiary(), 0, 255),
            iban: $this->iban(),
            cents: self::amountIn($this->value('/^(importo|ammontare)(?!\s*(commission|spes))/i')),
            orderedOn: $this->orderedOn(),
            description: mb_substr($this->value('/^(causale|motivo|informazioni (per|al) |descrizione)/i', extraRows: 2), 0, 1000),
            reference: preg_match('/\d{6}/', $reference) === 1 ? mb_substr($reference, 0, 100) : '',
        );
    }

    private function beneficiary(): string
    {
        // Alcune banche hanno un riquadro "Dati del beneficiario" con sotto solo "Nome"
        foreach ($this->rows as $index => $row) {
            foreach ($row as $cell) {
                if (preg_match('/^(dati (del )?)?beneficiario\s*:?$/i', $cell->text) !== 1) {
                    continue;
                }

                $name = $this->value('/^(cognome e nome|nome e cognome|nome|denominazione|ragione sociale|intestazione|intestatario)\b(\s*\/?\s*(denominazione|ragione sociale|cognome))?/i', $index + 1, $index + 6);

                if ($name !== '') {
                    return $name;
                }

                break 2;
            }
        }

        return $this->value('/^(nome|denominazione|ragione sociale|intestazione|intestatario)?(\s*\/?\s*(e )?(cognome|ragione sociale|denominazione))?\s*(del )?beneficiario(?!\s*(iban|bic))|^a favore di/i');
    }

    private function iban(): ?string
    {
        $labelled = Iban::find($this->value('/^iban\s*(del\s*)?(beneficiario|accredito|destinatario)|^(conto|c\/c)\s*(del\s*)?beneficiario|^coordinate (bancarie )?(del )?beneficiario/i'));

        if ($labelled !== null) {
            return $labelled;
        }

        $candidates = [];

        foreach ($this->rows as $index => $row) {
            foreach ($row as $cell) {
                $iban = Iban::find($cell->text);

                if ($iban !== null && ! $this->belongsToSender($index)) {
                    $candidates[$iban] = true;
                }
            }
        }

        // Con più di un IBAN possibile è meglio lasciarlo vuoto che indovinare
        return count($candidates) === 1 ? (string) array_key_first($candidates) : null;
    }

    /** Risale di qualche riga per capire se l'IBAN sta nel riquadro di chi paga */
    private function belongsToSender(int $index): bool
    {
        for ($i = $index; $i >= max(0, $index - 5); $i--) {
            $text = implode(' ', array_map(fn (PdfWord $cell) => $cell->text, $this->rows[$i]));

            if (preg_match('/beneficiari|a favore/i', $text) === 1) {
                return false;
            }

            if (preg_match('/ordinante|addebito/i', $text) === 1) {
                return true;
            }
        }

        return false;
    }

    private function orderedOn(): ?string
    {
        $labels = [
            '/^data\s*(di\s*|dell[\'’]\s*)?(esecuzione|addebito|contabile)/iu',
            '/^data\s*(e ora\s*)?(di\s*|dell[\'’]\s*)?(ordine|inserimento|operazione|disposizione|invio)/iu',
            '/^data/i',
        ];

        foreach ($labels as $label) {
            $day = self::dateIn($this->value($label));

            if ($day !== null) {
                return $day;
            }
        }

        foreach ($this->rows as $row) {
            foreach ($row as $cell) {
                $day = self::dateIn($cell->text);

                if ($day !== null) {
                    return $day;
                }
            }
        }

        return null;
    }

    /** Il valore scritto dopo l'etichetta, nella cella accanto o in quella sotto */
    private function value(string $label, int $from = 0, int $to = PHP_INT_MAX, int $extraRows = 0): string
    {
        foreach (array_slice($this->rows, $from, max(min($to, count($this->rows)) - $from, 0), true) as $index => $row) {
            foreach ($row as $position => $cell) {
                if (preg_match($label, $cell->text, $match) !== 1) {
                    continue;
                }

                $rest = (string) preg_replace('/^[^:]{0,25}:\s*/u', '', substr($cell->text, strlen($match[0])));
                $value = trim((string) preg_replace('/^[\s:.\-]+/', '', $rest));
                $left = $cell->left;
                $valueRow = $index;

                if ($value === '' && isset($row[$position + 1]) && preg_match(self::LABEL, $row[$position + 1]->text) !== 1) {
                    $value = $row[$position + 1]->text;
                    $left = $row[$position + 1]->left;
                }

                if ($value === '') {
                    $below = $this->cellBelow($index, $cell->left);

                    if ($below !== null) {
                        $value = $below->text;
                        $left = $below->left;
                        $valueRow = $index + 1;
                    }
                }

                if ($value !== '') {
                    return trim($value.$this->continuation($valueRow, $left, $extraRows));
                }
            }
        }

        return '';
    }

    private function cellBelow(int $index, float $left): ?PdfWord
    {
        foreach ($this->rows[$index + 1] ?? [] as $cell) {
            if (abs($cell->left - $left) < 25) {
                return preg_match(self::LABEL, $cell->text) === 1 ? null : $cell;
            }
        }

        return null;
    }

    /** Le righe successive di un valore lungo: da sole nella riga e allineate alla prima */
    private function continuation(int $index, float $left, int $rows): string
    {
        $text = '';

        for ($i = 1; $i <= $rows; $i++) {
            $row = $this->rows[$index + $i] ?? [];

            if (count($row) !== 1 || abs($row[0]->left - $left) > 6 || preg_match(self::LABEL, $row[0]->text) === 1) {
                break;
            }

            $text .= ' '.$row[0]->text;
        }

        return $text;
    }

    /**
     * Unisce le parole vicine: uno spazio largo separa due colonne.
     *
     * @return list<PdfWord>
     */
    private static function cells(PdfLine $line): array
    {
        $cells = [];

        foreach ($line->words as $word) {
            $last = array_key_last($cells);
            $previous = $last === null ? null : $cells[$last];
            $gap = $previous === null ? INF : $word->left - $previous->right;
            $followsLabel = $previous !== null && str_ends_with($previous->text, ':') && $gap > $line->height * 0.9;

            if ($gap < $line->height * 1.6 && ! $followsLabel) {
                $cells[$last] = $previous->joinedWith($word, ' ');
            } else {
                $cells[] = $word;
            }
        }

        return $cells;
    }

    private static function amountIn(string $text): ?int
    {
        return preg_match('/(\d{1,3}(?:\.\d{3})+|\d+),\d{2}/', $text, $match) === 1 ? StatementValue::cents($match[0]) : null;
    }

    private static function dateIn(string $text): ?string
    {
        return preg_match('/\b\d{1,2}[\/.\-]\d{1,2}[\/.\-](\d{4}|\d{2})\b/', $text, $match) === 1 ? StatementValue::day($match[0]) : null;
    }
}
