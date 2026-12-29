@php
    use App\Domain\Billing\Cents;

    $monthNames = ['Gennaio', 'Febbraio', 'Marzo', 'Aprile', 'Maggio', 'Giugno', 'Luglio', 'Agosto', 'Settembre', 'Ottobre', 'Novembre', 'Dicembre'];
@endphp
<div class="mb-4">
    <div class="row g-3 mb-4">
        @foreach ([
            ['Scadute', $summary['overdue'], $summary['overdue'] > 0 ? 'text-danger' : ''],
            ['Entro 30 giorni', $summary['soon'], ''],
            ['Più avanti', $summary['later'], ''],
            ['Senza scadenza', $summary['undated'], ''],
            [$isReceived ? 'Totale da pagare' : 'Totale da incassare', $summary['total'], ''],
        ] as [$label, $cents, $class])
            <div class="col-6 col-lg">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body">
                        <div class="text-body-secondary small">{{ $label }}</div>
                        <div class="fs-4 fw-bold {{ $class }}">{{ Cents::format($cents) }}</div>
                    </div>
                </div>
            </div>
        @endforeach
    </div>

    <details class="card border-0 shadow-sm mb-4 dues-calendar" wire:ignore.self>
        <summary class="card-body fw-semibold">Mese per mese</summary>
        <div class="card-body pt-0">
            <div class="d-flex align-items-center gap-2 mb-3">
                <label class="form-label mb-0" for="dues-year">Anno</label>
                <select id="dues-year" class="form-select w-auto" wire:model.live="year">
                    @foreach ($years as $option)
                        <option value="{{ $option }}">{{ $option }}</option>
                    @endforeach
                </select>
                <div class="ms-auto"><x-billing.print-button section="dues-calendar" /></div>
            </div>
            <p class="mb-2">
                In scadenza nel {{ $year }}: <strong>{{ Cents::format($calendar['total']) }}</strong> in {{ $calendar['count'] === 1 ? '1 rata' : $calendar['count'].' rate' }}.
                @if ($calendar['top']) Il mese più alto è {{ mb_strtolower($monthNames[$calendar['top'] - 1]) }}, con {{ Cents::format($calendar['months'][$calendar['top']]['cents']) }}. @endif
            </p>
            @if ($calendar['before'] > 0)
                <p class="text-danger mb-2">Scadenze degli anni precedenti ancora aperte, fuori dal totale: {{ Cents::format($calendar['before']) }}.</p>
            @endif
            <p class="small text-body-secondary d-print-none">Clicca su un mese per vedere le sue rate.</p>
            <div class="overflow-auto">
                <table class="table table-sm mb-0">
                    <thead><tr><th scope="col">Mese</th><th scope="col">Rate</th><th scope="col" class="w-25"><span class="visually-hidden">Confronto</span></th><th scope="col" class="text-end">Residuo in scadenza</th><th scope="col" class="text-end">Progressivo</th></tr></thead>
                    <tbody>
                        @foreach ($calendar['months'] as $month => $row)
                            <tr>
                                <td>@if ($row['count'])<button type="button" class="btn btn-link p-0" wire:click="showMonth({{ $month }})">{{ $monthNames[$month - 1] }}</button>@else{{ $monthNames[$month - 1] }}@endif</td>
                                <td>{{ $row['count'] ?: '-' }} @if ($row['overdue']) <span class="small text-danger">{{ $row['overdue'] === 1 ? '1 scaduta' : $row['overdue'].' scadute' }}</span> @endif</td>
                                <td class="align-middle" aria-hidden="true">@if ($row['cents'])<span class="d-block rounded-1 bg-primary" style="height: .5rem; width: {{ number_format($row['cents'] / $calendar['months'][$calendar['top']]['cents'] * 100, 2, '.', '') }}%"></span>@endif</td>
                                <td class="text-end">{{ $row['cents'] ? Cents::format($row['cents']) : '-' }}</td>
                                <td class="text-end text-body-secondary">{{ Cents::format($row['running']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot><tr class="fw-semibold"><td>Totale {{ $year }}</td><td>{{ $calendar['count'] }}</td><td></td><td class="text-end">{{ Cents::format($calendar['total']) }}</td><td></td></tr></tfoot>
                </table>
            </div>
        </div>
    </details>

    @if ($monthDues->isNotEmpty())
        <x-billing.detail :title="($isReceived ? 'Rate da pagare a ' : 'Rate da incassare a ').mb_strtolower($monthNames[$monthDues->first()->due_on->month - 1]).' '.$monthDues->first()->due_on->year" :id="'dues-'.$monthDues->first()->due_on->format('Y-m')">
            <table class="table table-sm mb-0">
                <thead><tr><th scope="col">Fattura</th><th scope="col">{{ $isReceived ? 'Fornitore' : 'Cliente' }}</th><th scope="col">Scadenza</th><th scope="col">Situazione</th><th scope="col" class="text-end">Residuo</th></tr></thead>
                <tbody>
                    @foreach ($monthDues as $due)
                        @php $late = $due->toLine()->daysLate($today); $left = (int) $today->diffInDays($due->due_on); @endphp
                        <tr>
                            <td>{{ $due->invoice->number }} <span class="small text-body-secondary">del {{ $due->invoice->issued_on->format('d/m/Y') }}</span></td>
                            <td>{{ $due->invoice->counterparty_name }}</td>
                            <td class="text-nowrap">{{ $due->due_on->format('d/m/Y') }}</td>
                            <td class="{{ $late ? 'text-danger' : '' }}">{{ match (true) { $late === 1 => 'Scaduta da 1 giorno', $late > 1 => "Scaduta da {$late} giorni", $left === 0 => 'Scade oggi', $left === 1 => 'Scade domani', default => "Tra {$left} giorni" } }}</td>
                            <td class="text-end text-nowrap">{{ Cents::format($due->residualCents()) }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot><tr class="fw-semibold"><td colspan="4">Somma</td><td class="text-end text-nowrap">{{ Cents::format($monthDues->sum(fn ($due) => $due->residualCents())) }}</td></tr></tfoot>
            </table>
        </x-billing.detail>
    @endif
</div>
