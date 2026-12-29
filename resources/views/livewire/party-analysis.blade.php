@php
    use App\Domain\Billing\Cents;
    use App\Livewire\PartyAnalysis;
    use Carbon\CarbonImmutable;

    $isClients = $selected === 'clienti';
    $shortMonth = fn (string $month) => CarbonImmutable::parse($month.'-01')->locale('it')->translatedFormat('M y');
    $percent = fn (float $share) => $share > 0 && $share < 0.1 ? 'meno dello 0,1%' : number_format($share, $share < 10 ? 1 : 0, ',', '.').'%';
    $days = fn (int $count) => $count === 1 ? '1 giorno' : "{$count} giorni";
    $isEmpty = $report ? $report->parties === [] : $breakdown->isEmpty();
    $title = match ($selected) {
        'clienti' => 'Bonifici ricevuti dai clienti',
        'fornitori' => 'Pagamenti a fornitori e collaboratori',
        default => 'Entrate e uscite del conto',
    };
@endphp
<div class="my-3">
    <ul class="nav nav-pills justify-content-center mb-3">
        @foreach (PartyAnalysis::VIEWS as $key => $label)
            <li class="nav-item"><button type="button" class="nav-link {{ $selected === $key ? 'active' : '' }}" @if ($selected === $key) aria-current="page" @endif wire:click="$set('view', '{{ $key }}')">{{ $label }}</button></li>
        @endforeach
    </ul>

    <div class="d-flex flex-wrap align-items-end gap-3 mb-3 d-print-none">
        <div>
            <label class="form-label" for="party-period">Periodo</label>
            <select id="party-period" class="form-select" wire:model.live="period">
                @foreach (PartyAnalysis::PERIODS as $key => $label) <option value="{{ $key }}">{{ $label }}</option> @endforeach
            </select>
        </div>
        @if ($selectedPeriod === 'date')
            <div><label class="form-label" for="party-from">Dal</label><input type="date" id="party-from" class="form-control" wire:model.live.debounce.500ms="from"></div>
            <div><label class="form-label" for="party-to">Al</label><input type="date" id="party-to" class="form-control" wire:model.live.debounce.500ms="to"></div>
        @endif
        <div class="ms-auto"><x-billing.print-button /></div>
    </div>

    <h2 class="h5">{{ $title }}, dal {{ $from_on->format('d/m/Y') }} al {{ $to_on->format('d/m/Y') }}</h2>
    @if ($coverage && ($from_on->lt($coverage[0]) || $to_on->gt($coverage[1])))
        <div class="alert alert-info">I movimenti della banca vanno dal {{ $coverage[0]->format('d/m/Y') }} al {{ $coverage[1]->format('d/m/Y') }}: fuori da queste date il periodo è incompleto.</div>
    @endif

    @if ($isEmpty)
        <div class="alert alert-info">
            Nessun movimento in questo periodo.
            @unless ($coverage) Importa un estratto conto dalla pagina <a class="alert-link" href="{{ route('tesoreria.movimenti') }}">Movimenti</a>. @endunless
        </div>
    @elseif ($report)
        @php $first = $report->parties[0]; @endphp
        <x-billing.tiles :tiles="[
            [$isClients ? 'Incassato' : 'Pagato', Cents::format($report->total), $report->count === 1 ? '1 bonifico' : $report->count.' bonifici'],
            [$isClients ? 'Primo cliente' : 'Primo fornitore', $first['name'], Cents::format($first['total']).', '.$percent($first['share'])],
            ['Peso dei primi tre', $percent($report->topThreeShare())],
            [$isClients ? 'Giorni medi per incassare' : 'Giorni medi per pagare', $report->averageDays === null ? 'Non noti' : $report->averageDays, $report->averageDays === null ? 'Servono fatture abbinate ai movimenti' : 'Su '.$report->daysCount.' fatture'.($report->estimatedCount ? ', '.$report->estimatedCount.' con data stimata' : '')],
        ]" />
    @else
        <x-billing.tiles :tiles="[
            ['Entrate', Cents::format($breakdown->income)],
            ['Uscite', Cents::format($breakdown->costs)],
            ['Differenza', Cents::format($breakdown->income - $breakdown->costs), $breakdown->income < $breakdown->costs ? 'È uscito più di quanto è entrato' : 'È entrato più di quanto è uscito', $breakdown->income < $breakdown->costs ? 'text-danger' : ''],
            ['Spesa più grande', $breakdown->categories[0]['name'] ?? '-', isset($breakdown->categories[0]) ? Cents::format($breakdown->categories[0]['total']).', '.$percent($breakdown->categories[0]['share']) : null],
        ]" />
    @endif

    @if ($movements->isNotEmpty())
        <div class="card border-primary shadow-sm mb-4 party-detail" wire:key="detail-{{ md5($selected.$detailName) }}" x-data x-init="$nextTick(() => { $el.scrollIntoView({ block: 'start' }); $refs.title.focus({ preventScroll: true }); })">
            <div class="card-body">
                <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                    <div>
                        <h2 class="h5 mb-1" tabindex="-1" x-ref="title">{{ $detailName }}</h2>
                        <p class="small text-body-secondary mb-2">Dal {{ $from_on->format('d/m/Y') }} al {{ $to_on->format('d/m/Y') }}, dal più recente.</p>
                    </div>
                    <div class="d-flex gap-2">
                        <x-billing.print-button section="party-detail" />
                        <button type="button" class="btn btn-sm btn-outline-secondary" wire:click="close">Chiudi</button>
                    </div>
                </div>
                <div class="overflow-auto">
                    <table class="table table-sm mb-0">
                        <thead><tr><th scope="col">Data</th><th scope="col">Descrizione</th>@if ($selected === 'fornitori')<th scope="col">Ricevuta</th>@endif<th scope="col" class="text-end">Importo</th></tr></thead>
                        <tbody>
                            @foreach ($movements as $movement)
                                @if ($report)
                                    <tr>
                                        <td class="text-nowrap">{{ $movement->on->format('d/m/Y') }}</td>
                                        <td class="text-break">
                                            {{ $movement->description ?: '-' }}
                                            @if ($movement->isPending) <span class="badge rounded-pill text-bg-warning">In attesa, fuori dalla somma</span> @endif
                                            @if ($movement->isUnverified) <span class="badge rounded-pill text-bg-secondary">Dalla ricevuta, non verificato in banca</span> @endif
                                        </td>
                                        @if ($selected === 'fornitori')
                                            <td>@foreach ($receipts[$movement->transferId] ?? [] as $media) <a href="{{ route('media.download', $media) }}" title="{{ $media->file_name }}"><i class="bi bi-file-earmark-pdf" aria-hidden="true"></i> Scarica</a> @endforeach</td>
                                        @endif
                                        <td class="text-end text-nowrap">{{ Cents::format($movement->cents) }}</td>
                                    </tr>
                                @else
                                    <tr><td class="text-nowrap">{{ $movement->booked_on->format('d/m/Y') }}</td><td class="text-break">{{ $movement->description }}</td><td class="text-end text-nowrap">{{ Cents::format(-$movement->cents()) }}</td></tr>
                                @endif
                            @endforeach
                        </tbody>
                        <tfoot><tr class="fw-semibold">
                            <td colspan="{{ $selected === 'fornitori' ? 3 : 2 }}">Somma</td>
                            <td class="text-end text-nowrap">{{ Cents::format($report ? $movements->reject(fn ($movement) => $movement->isPending)->sum('cents') : -$movements->sum(fn ($movement) => $movement->cents())) }}</td>
                        </tr></tfoot>
                    </table>
                </div>
            </div>
        </div>
    @endif

    @if (! $isEmpty && $report)
        <div class="card border-0 shadow-sm mb-4"><div class="card-body">
            <div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-2">
                <div>
                    <h2 class="h5 mb-1">{{ $isClients ? 'Quanto ha pagato ogni cliente' : 'Quanto abbiamo pagato a ognuno' }}</h2>
                    <p class="small text-body-secondary mb-0 d-print-none">Clicca su un nome per vedere tutti i suoi bonifici.</p>
                </div>
                <input type="search" class="form-control w-auto" placeholder="Cerca un nome" aria-label="Cerca un nome" wire:model.live.debounce.300ms="search">
            </div>
            <div class="overflow-auto">
                <table class="table table-sm align-middle mb-0">
                    <thead><tr>
                        <th scope="col">{{ $isClients ? 'Cliente' : 'Beneficiario' }}</th><th scope="col" class="text-end">Bonifici</th><th scope="col">Ultimo</th>
                        <th scope="col" class="text-end">Giorni in media</th>
                        @if ($report->pending) <th scope="col" class="text-end">In attesa</th> @endif
                        <th scope="col" class="text-end">Totale</th><th scope="col" class="text-end">Quota</th>
                    </tr></thead>
                    <tbody>
                        @forelse ($rows as $party)
                            <tr wire:key="party-{{ md5($party['name']) }}">
                                <td class="text-break"><button type="button" class="btn btn-link p-0 text-start" wire:click="show(@js($party['name']))">{{ $party['name'] }}</button></td>
                                <td class="text-end">{{ $party['count'] }}</td>
                                <td class="text-nowrap">{{ $party['lastOn']?->format('d/m/Y') ?? '-' }}</td>
                                <td class="text-end text-nowrap">{{ $party['days'] ?? '-' }} @if ($party['isEstimated']) <span class="small text-body-secondary">stima</span> @endif</td>
                                @if ($report->pending) <td class="text-end text-nowrap">{{ $party['pending'] ? Cents::format($party['pending']) : '-' }}</td> @endif
                                <td class="text-end text-nowrap fw-semibold">{{ Cents::format($party['total']) }}</td>
                                <td class="text-end text-nowrap">{{ $percent($party['share']) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="text-body-secondary">Nessun nome corrisponde alla ricerca.</td></tr>
                        @endforelse
                    </tbody>
                    @if ($rows->isNotEmpty())
                        <tfoot><tr class="fw-semibold">
                            <td>Totale</td><td class="text-end">{{ $rows->sum('count') }}</td><td></td><td></td>
                            @if ($report->pending) <td class="text-end text-nowrap">{{ Cents::format($rows->sum('pending')) }}</td> @endif
                            <td class="text-end text-nowrap">{{ Cents::format($rows->sum('total')) }}</td><td></td>
                        </tr></tfoot>
                    @endif
                </table>
            </div>
            <p class="small text-body-secondary mt-3 mb-0">
                I giorni vanno dalla data della fattura al bonifico, per le fatture abbinate ai movimenti.
                @if ($report->estimatedCount) «Stima»: il cliente non scrive la data nella causale, quindi si ricava dalle fatture con il numero vicino. @endif
                @if ($report->pending) I bonifici in attesa non risultano ancora usciti dal conto e non sono nella somma. @endif
                @if ($report->unverifiedCount) {{ $report->unverifiedCount === 1 ? '1 pagamento è precedente' : $report->unverifiedCount.' pagamenti sono precedenti' }} ai movimenti caricati: {{ $report->unverifiedCount === 1 ? 'conta' : 'contano' }} dalla ricevuta. @endif
            </p>
        </div></div>

        @if (count($report->months) > 1)
            <div class="card border-0 shadow-sm mb-4"><div class="card-body">
                <h2 class="h5">{{ $isClients ? 'Incassi per mese' : 'Pagamenti per mese' }}</h2>
                <x-billing.chart :label="$title.' per mese'" :config="[
                    'type' => 'bar',
                    'categories' => array_map($shortMonth, array_keys($report->months)),
                    'series' => [['name' => $isClients ? 'Incassato' : 'Pagato', 'data' => array_map(fn ($cents) => $cents / 100, array_values($report->months))]],
                ]" />
                <x-billing.month-table :months="array_keys($report->months)" :rows="$rows->where('total', '>', 0)->values()->all()" :heading="$isClients ? 'Cliente' : 'Beneficiario'" />
            </div></div>
        @endif
    @elseif (! $isEmpty)
        <div class="card border-0 shadow-sm mb-4"><div class="card-body">
            <h2 class="h5">Uscite per tipo di spesa</h2>
            <p class="small text-body-secondary d-print-none">Clicca su un tipo di spesa per vedere i movimenti.</p>
            <x-billing.bars :selected="$detailName" :rows="$rows->map(fn ($row) => ['name' => $row['name'], 'value' => $row['total'], 'text' => Cents::format($row['total']), 'note' => $percent($row['share'])])->all()" />
        </div></div>
        <div class="card border-0 shadow-sm mb-4"><div class="card-body">
            <h2 class="h5">Mese per mese</h2>
            @if (count($breakdown->months) > 1)
                <x-billing.chart label="Entrate e uscite per mese" :config="[
                    'type' => 'bar',
                    'categories' => array_map($shortMonth, array_keys($breakdown->months)),
                    'series' => [
                        ['name' => 'Entrate', 'data' => array_map(fn ($row) => $row['income'] / 100, array_values($breakdown->months))],
                        ['name' => 'Uscite', 'data' => array_map(fn ($row) => $row['costs'] / 100, array_values($breakdown->months))],
                    ],
                ]" />
            @endif
            <div class="overflow-auto mb-3">
                <table class="table table-sm mb-0">
                    <thead><tr><th scope="col">Mese</th><th scope="col" class="text-end">Entrate</th><th scope="col" class="text-end">Uscite</th></tr></thead>
                    <tbody>@foreach ($breakdown->months as $month => $row)<tr><td>{{ $shortMonth($month) }}</td><td class="text-end">{{ Cents::format($row['income']) }}</td><td class="text-end">{{ Cents::format($row['costs']) }}</td></tr>@endforeach</tbody>
                </table>
            </div>
            <h3 class="h6">Uscite per tipo e per mese</h3>
            <x-billing.month-table :months="array_keys($breakdown->months)" :rows="$breakdown->categories" heading="Tipo di spesa" />
            <p class="small text-body-secondary mt-3 mb-0">I giri tra conti propri sono esclusi. Il primo e l'ultimo mese possono essere incompleti.</p>
        </div></div>
    @endif
</div>
