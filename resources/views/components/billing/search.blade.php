@props(['label'])

{{--
    Ricerca immediata tra le righe già nella pagina. Va dentro x-data="billingSearch()" (in x-billing.page); ogni riga porta il testo
    in data-search, in minuscolo, e si mostra con x-show="found($el)".
--}}
<label style="max-width: 420px; margin-bottom: 12px">{{ $label }}<input type="search" x-model="search"></label>
<p x-show="isEmpty()" x-cloak>Nessun risultato per «<span x-text="search.trim()"></span>».</p>
