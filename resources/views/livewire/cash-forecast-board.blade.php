@php
    use App\Domain\Billing\Cents;
    use App\Domain\Treasury\CashForecast;
    use App\Domain\Treasury\ForecastEntry;
    use App\Livewire\CashForecastBoard;

    $monthName = fn ($month) => \Illuminate\Support\Str::ucfirst($month->locale('it')->translatedFormat('F Y'));
@endphp
<div>
    <div class="row g-3 mb-3">
        <div class="col-12 col-md-4 col-xl">
            <div class="card border-0 shadow-sm h-100"><div class="card-body">
                <div class="text-body-secondary small">Sul conto{{ $balance['on'] ? ' al '.$balance['on']->format('d/m/Y') : '' }}</div>
                <div class="fs-4 fw-bold">{{ $balance['cents'] === null ? 'Non noto' : Cents::format($balance['cents']) }}</div>
            </div></div>
        </div>
        @foreach ($forecast->months as $month)
            <div class="col-6 col-md-4 col-xl">
                <div class="card border-0 shadow-sm h-100"><div class="card-body">
                    <div class="text-body-secondary small">Fine {{ mb_strtolower($monthName($month->month)) }}</div>
                    <div class="fs-4 fw-bold {{ ($month->closingCents ?? 0) < 0 ? 'text-danger' : '' }}">{{ $month->closingCents === null ? '-' : Cents::format($month->closingCents) }}</div>
                </div></div>
            </div>
        @endforeach
    </div>

    @if ($balance['cents'] === null)
        <div class="alert alert-info">Il saldo del conto non è noto: importa un estratto conto che lo contiene o scrivilo nelle impostazioni. Per ora vedi solo entrate e uscite.</div>
    @elseif ($balance['unknown'] > 0)
        <div class="alert alert-warning">{{ $balance['unknown'] === 1 ? 'Un conto non ha' : $balance['unknown'].' conti non hanno' }} un saldo noto e {{ $balance['unknown'] === 1 ? 'non è' : 'non sono' }} nel totale.</div>
    @endif
    @if ($forecast->firstNegativeOn)
        <div class="alert alert-danger" role="alert"><i class="bi bi-exclamation-triangle"></i> Il saldo previsto va sotto zero il {{ $forecast->firstNegativeOn->format('d/m/Y') }}.</div>
    @endif
    @if ($unconfirmedTransfers || $unconfirmedExpenses)
        <div class="alert alert-warning">
            <strong>Contate due volte finché non confermi</strong>
            <ul class="mb-0">
                @if ($unconfirmedExpenses)
                    <li>{{ $unconfirmedExpenses === 1 ? '1 spesa prevista sembra già uscita' : $unconfirmedExpenses.' spese previste sembrano già uscite' }} dal conto.</li>
                @endif
                @if ($unconfirmedTransfers)
                    <li>{{ $unconfirmedTransfers === 1 ? '1 bonifico in attesa sembra già uscito' : $unconfirmedTransfers.' bonifici in attesa sembrano già usciti' }} dal conto.</li>
                @endif
            </ul>
            <a class="alert-link" href="{{ route('tesoreria.movimenti') }}">Controlla gli abbinamenti nei movimenti</a>
        </div>
    @endif
    @if ($forecast->overdue || $forecast->undated || $payableCount)
        <div class="alert alert-warning">
            <strong>Fuori dal saldo previsto</strong>
            <ul class="mb-0">
                @if ($forecast->overdue)
                    <li>{{ count($forecast->overdue) === 1 ? '1 incasso scaduto' : count($forecast->overdue).' incassi scaduti' }}, {{ Cents::format(CashForecast::total($forecast->overdue)) }}: se sai quando arrivano, scrivi la data prevista nello <a class="alert-link" href="{{ route('fatture.scadenze') }}">scadenzario</a>.</li>
                @endif
                @if ($forecast->undated)
                    <li>{{ count($forecast->undated) === 1 ? '1 incasso' : count($forecast->undated).' incassi' }} senza scadenza, {{ Cents::format(CashForecast::total($forecast->undated)) }}.</li>
                @endif
                @if ($payableCount)
                    <li>{{ $payableCount === 1 ? '1 rata' : $payableCount.' rate' }} di <a class="alert-link" href="{{ route('fatture.scadenze', ['direzione' => 'ricevute']) }}">fatture ricevute da pagare</a>, {{ Cents::format($payableCents) }}: aggiungi tra le spese presunte quelle che non sono già tra le voci ricorrenti.</li>
                @endif
            </ul>
        </div>
    @endif

    @if ($chart)
        <div class="card border-0 shadow-sm mb-4"><div class="card-body">
            <h2 class="h5">Saldo previsto</h2>
            <x-billing.chart label="Saldo previsto del conto nei prossimi mesi" :config="$chart" />
        </div></div>
    @endif

    @foreach ($forecast->months as $month)
        @php $key = $month->month->format('Y-m'); @endphp
        <div class="card border-0 shadow-sm mb-4 forecast-month" wire:key="month-{{ $key }}">
            <div class="card-body">
                <div class="d-flex flex-wrap justify-content-between gap-2">
                    <h2 class="h5">{{ $monthName($month->month) }}</h2>
                    <span class="text-body-secondary">Entrate {{ Cents::format($month->incomeCents) }} · Uscite {{ Cents::format($month->expenseCents) }}
                        <x-billing.print-button class="ms-2" section="forecast-month" /></span>
                </div>
                <div class="overflow-auto">
                    <table class="table table-sm align-middle mb-0">
                        <thead><tr><th>Data</th><th>Descrizione</th><th>Tipo</th><th class="text-end">Importo</th><th class="text-end">Saldo</th>@if ($canEdit)<th></th>@endif</tr></thead>
                        <tbody>
                            <tr class="text-body-secondary"><td></td><td>Saldo iniziale</td><td></td><td></td><td class="text-end text-nowrap">{{ $month->openingCents === null ? '-' : Cents::format($month->openingCents) }}</td>@if ($canEdit)<td></td>@endif</tr>
                            @foreach ($month->rows as $row)
                                @php $entry = $row['entry']; @endphp
                                <tr wire:key="entry-{{ $key }}-{{ $entry->kind }}-{{ $entry->sourceId }}">
                                    <td class="text-nowrap">{{ $entry->on->format('d/m/Y') }}</td>
                                    <td>{{ $entry->label }}</td>
                                    <td class="text-nowrap">{{ CashForecastBoard::kindLabel($entry) }}</td>
                                    <td class="text-end text-nowrap {{ $entry->cents > 0 ? 'text-success-emphasis' : '' }}">{{ Cents::format($entry->cents) }}</td>
                                    <td class="text-end text-nowrap {{ ($row['balance'] ?? 0) < 0 ? 'text-danger fw-semibold' : '' }}">{{ $row['balance'] === null ? '-' : Cents::format($row['balance']) }}</td>
                                    @if ($canEdit)
                                        <td class="text-end">
                                            @if ($entry->kind === ForecastEntry::RECURRING)
                                                <div class="dropdown">
                                                    <button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown" data-bs-popper-config='{"strategy":"fixed"}' aria-expanded="false">Azioni</button>
                                                    <ul class="dropdown-menu">
                                                        <li><button type="button" class="dropdown-item" wire:click="markPaid({{ $entry->sourceId }}, '{{ $key }}')">Segna come pagata</button></li>
                                                        <li><button type="button" class="dropdown-item" wire:click="skipMonth({{ $entry->sourceId }}, '{{ $key }}')">Salta questo mese</button></li>
                                                        <li><button type="button" class="dropdown-item text-danger" wire:click="endFrom({{ $entry->sourceId }}, '{{ $key }}')" wire:confirm="Togliere «{{ $entry->label }}» da questo mese in poi?">Termina da questo mese</button></li>
                                                    </ul>
                                                </div>
                                            @elseif ($entry->kind === ForecastEntry::PLANNED)
                                                <button type="button" class="btn btn-sm btn-outline-secondary" wire:click="excludePlanned({{ $entry->sourceId }})">Non contare</button>
                                            @endif
                                        </td>
                                    @endif
                                </tr>
                            @endforeach
                            <tr class="fw-semibold"><td></td><td>Saldo finale</td><td></td><td></td><td class="text-end text-nowrap">{{ $month->closingCents === null ? '-' : Cents::format($month->closingCents) }}</td>@if ($canEdit)<td></td>@endif</tr>
                        </tbody>
                    </table>
                </div>
                @if (! empty($settled[$key]))
                    <ul class="list-unstyled small mt-3 mb-0">
                        @foreach ($settled[$key] as $state)
                            <li class="d-flex align-items-center gap-2" wire:key="settled-{{ $state->id }}">
                                <span class="text-body-secondary">{{ $state->expense->name }}: {{ $state->isPaid() ? 'già pagata' : 'saltata questo mese' }}</span>
                                @if ($canEdit && $state->bank_transaction_id === null)
                                    <button type="button" class="btn btn-link btn-sm p-0 d-print-none" wire:click="restoreMonth({{ $state->recurring_expense_id }}, '{{ $key }}')">Rimetti</button>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </div>
    @endforeach
</div>
