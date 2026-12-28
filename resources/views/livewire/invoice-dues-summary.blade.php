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

    <details class="card border-0 shadow-sm">
        <summary class="card-body fw-semibold">Mese per mese</summary>
        <div class="card-body pt-0">
            <div class="d-flex align-items-center gap-2 mb-3">
                <label class="form-label mb-0" for="dues-year">Anno</label>
                <select id="dues-year" class="form-select w-auto" wire:model.live="year">
                    @foreach ($years as $option)
                        <option value="{{ $option }}">{{ $option }}</option>
                    @endforeach
                </select>
            </div>
            @if ($calendar['before'] > 0)
                <p class="text-danger mb-2">Scadenze degli anni precedenti ancora aperte, fuori dal totale: {{ Cents::format($calendar['before']) }}.</p>
            @endif
            <div class="table-responsive">
                <table class="table table-sm mb-0">
                    <thead><tr><th scope="col">Mese</th><th scope="col" class="text-end">Residuo in scadenza</th><th scope="col" class="text-end">Progressivo</th></tr></thead>
                    <tbody>
                        @foreach ($calendar['months'] as $month => $row)
                            <tr>
                                <td>{{ $monthNames[$month - 1] }}</td>
                                <td class="text-end">{{ $row['cents'] ? Cents::format($row['cents']) : '-' }}</td>
                                <td class="text-end text-body-secondary">{{ Cents::format($row['running']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot><tr class="fw-semibold"><td>Totale {{ $year }}</td><td class="text-end">{{ Cents::format($calendar['total']) }}</td><td></td></tr></tfoot>
                </table>
            </div>
        </div>
    </details>
</div>
