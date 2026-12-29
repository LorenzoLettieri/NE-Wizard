@props(['link', 'text', 'incoming', 'action', 'disabled' => false, 'label' => 'Collegato a'])

{{--
    Scelta "Collegato a" di un movimento. L'elenco completo è scritto una volta sola nella pagina (linkChoices,
    in x-data) e si carica nella casella quando la si apre: ripeterlo per centinaia di righe la renderebbe pesante.
--}}
<select aria-label="{{ $label }}" @disabled($disabled)
    x-on:focus="fillLinks($el, '{{ $incoming ? 'in' : 'out' }}')" x-on:pointerdown="fillLinks($el, '{{ $incoming ? 'in' : 'out' }}')"
    x-on:change="{{ $action }}">
    <option value="">Nessun collegamento</option>
    @if ($link !== '')
        <option value="{{ $link }}" selected>{{ $text }}</option>
    @endif
</select>
