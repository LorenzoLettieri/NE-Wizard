<?php

namespace Tests\Support;

/**
 * Costruisce fatture elettroniche inventate. Le partite IVA hanno la cifra di controllo giusta ma sono finte.
 */
final class FatturaPaXml
{
    public const OUR_VAT = '12345678903';

    public const CLIENT_VAT = '01234567897';

    public const SUPPLIER_VAT = '11111111115';

    public static function issued(array $body = []): string
    {
        return self::file(['name' => 'Nostra Srl', 'vat' => self::OUR_VAT], ['name' => 'Cliente Srl', 'vat' => self::CLIENT_VAT], [$body]);
    }

    public static function received(array $body = []): string
    {
        return self::file(['name' => 'Fornitore Srl', 'vat' => self::SUPPLIER_VAT], ['name' => 'Nostra Srl', 'vat' => self::OUR_VAT], [$body]);
    }

    /** @param  list<array<string, mixed>>  $bodies */
    public static function file(array $seller, array $buyer, array $bodies): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<p:FatturaElettronica versione="FPR12" xmlns:p="http://ivaservizi.agenziaentrate.gov.it/docs/xsd/fatture/v1.2"><FatturaElettronicaHeader>'
            .'<DatiTrasmissione><CodiceDestinatario>ABC1234</CodiceDestinatario></DatiTrasmissione>'
            .'<CedentePrestatore>'.self::party($seller).'</CedentePrestatore>'
            .'<CessionarioCommittente>'.self::party($buyer).'</CessionarioCommittente>'
            .'</FatturaElettronicaHeader>'.implode('', array_map(self::body(...), $bodies)).'</p:FatturaElettronica>';
    }

    private static function party(array $party): string
    {
        return '<DatiAnagrafici>'
            .(isset($party['vat']) ? "<IdFiscaleIVA><IdPaese>IT</IdPaese><IdCodice>{$party['vat']}</IdCodice></IdFiscaleIVA>" : '')
            .(isset($party['cf']) ? "<CodiceFiscale>{$party['cf']}</CodiceFiscale>" : '')
            ."<Anagrafica><Denominazione>{$party['name']}</Denominazione></Anagrafica></DatiAnagrafici>"
            .'<Sede><Indirizzo>Via Inventata</Indirizzo><NumeroCivico>1</NumeroCivico><CAP>20100</CAP><Comune>Milano</Comune><Provincia>MI</Provincia><Nazione>IT</Nazione></Sede>';
    }

    /**
     * Chiavi: type, number, date, taxable, vat, rate, nature, split, total, withholding, dues ([data, importo]), credited ([numero, data]).
     */
    public static function body(array $values): string
    {
        $values += ['type' => 'TD01', 'number' => '1/A', 'date' => '2026-11-01', 'taxable' => '1000.00', 'vat' => '220.00', 'rate' => '22.00', 'dues' => [['2026-12-01', '1220.00']]];
        $total = $values['total'] ?? number_format((float) $values['taxable'] + (float) $values['vat'], 2, '.', '');

        return '<FatturaElettronicaBody><DatiGenerali><DatiGeneraliDocumento>'
            ."<TipoDocumento>{$values['type']}</TipoDocumento><Divisa>EUR</Divisa><Data>{$values['date']}</Data><Numero>{$values['number']}</Numero>"
            .(isset($values['withholding']) ? "<DatiRitenuta><TipoRitenuta>RT01</TipoRitenuta><ImportoRitenuta>{$values['withholding']}</ImportoRitenuta></DatiRitenuta>" : '')
            ."<ImportoTotaleDocumento>{$total}</ImportoTotaleDocumento><Causale>Lavori inventati</Causale></DatiGeneraliDocumento>"
            .implode('', array_map(fn (array $row) => "<DatiFattureCollegate><IdDocumento>{$row[0]}</IdDocumento><Data>{$row[1]}</Data></DatiFattureCollegate>", $values['credited'] ?? []))
            .'</DatiGenerali><DatiBeniServizi><DatiRiepilogo>'
            ."<AliquotaIVA>{$values['rate']}</AliquotaIVA>".(isset($values['nature']) ? "<Natura>{$values['nature']}</Natura>" : '')
            ."<ImponibileImporto>{$values['taxable']}</ImponibileImporto><Imposta>{$values['vat']}</Imposta>"
            .(! empty($values['split']) ? '<EsigibilitaIVA>S</EsigibilitaIVA>' : '')
            .'</DatiRiepilogo></DatiBeniServizi>'
            .($values['dues'] === [] ? '' : '<DatiPagamento><CondizioniPagamento>TP01</CondizioniPagamento>'.implode('', array_map(
                fn (array $due) => '<DettaglioPagamento><ModalitaPagamento>MP05</ModalitaPagamento>'
                    .($due[0] === null ? '' : "<DataScadenzaPagamento>{$due[0]}</DataScadenzaPagamento>")
                    ."<ImportoPagamento>{$due[1]}</ImportoPagamento></DettaglioPagamento>",
                $values['dues'],
            )).'</DatiPagamento>')
            .'</FatturaElettronicaBody>';
    }
}
