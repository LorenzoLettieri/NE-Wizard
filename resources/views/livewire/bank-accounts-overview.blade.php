@php
    use App\Domain\Billing\Cents;
@endphp
<div>
    <div class="row g-3 mb-3">
        @forelse ($balances as $balance)
            <div class="col-12 col-md-6 col-xl-3">
                <div class="card border-0 shadow-sm h-100"><div class="card-body">
                    <div class="text-body-secondary small">{{ $balance['account']->name }}</div>
                    @if ($balance['cents'] === null)
                        <div class="fs-5 fw-semibold">Saldo non noto</div>
                        <div class="small text-body-secondary">Nessun estratto conto lo contiene: si può scrivere nelle impostazioni.</div>
                    @else
                        <div class="fs-4 fw-bold {{ $balance['cents'] < 0 ? 'text-danger' : '' }}">{{ Cents::format($balance['cents']) }}</div>
                        <div class="small text-body-secondary">al {{ $balance['on']->format('d/m/Y') }}{{ $balance['isManual'] ? ', da un saldo scritto a mano' : '' }}</div>
                    @endif
                </div></div>
            </div>
        @empty
            <div class="col-12"><div class="alert alert-info mb-0">Nessun conto. @if (auth()->user()->canEditTreasury()) Aggiungilo nelle <a class="alert-link" href="{{ route('fatture.impostazioni') }}">impostazioni</a>. @endif</div></div>
        @endforelse
    </div>

    @if ($statements->isNotEmpty())
        <details class="mb-4">
            <summary class="fw-semibold">Estratti conto importati ({{ $statements->count() }})</summary>
            <div class="overflow-auto mt-2">
                <table class="table table-sm align-middle">
                    <thead><tr><th>Conto</th><th>File</th><th>Periodo</th><th class="text-end">Movimenti</th><th class="text-end">Saldo finale</th><th>Importato</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($statements as $statement)
                            <tr wire:key="statement-{{ $statement->id }}">
                                <td>{{ $statement->account->name }}</td>
                                <td class="text-break">{{ $statement->file_name }}</td>
                                <td class="text-nowrap">{{ $statement->period_from->format('d/m/Y') }} – {{ $statement->period_to->format('d/m/Y') }}</td>
                                <td class="text-end">{{ $statement->transactions_count }}</td>
                                <td class="text-end text-nowrap">{{ $statement->closing_balance === null ? '-' : Cents::format(Cents::from($statement->closing_balance)) }}</td>
                                <td class="text-nowrap">{{ $statement->created_at->timezone('Europe/Rome')->format('d/m/Y') }}{{ $statement->user ? ' · '.$statement->user->name : '' }}</td>
                                <td class="text-end">
                                    @can('delete', $statement)
                                        <button type="button" class="btn btn-sm btn-outline-danger" wire:click="deleteStatement({{ $statement->id }})"
                                            wire:confirm="Eliminare questo estratto conto con i suoi {{ $statement->transactions_count }} movimenti{{ $statement->payments_count ? " e i {$statement->payments_count} pagamenti di fatture che ne derivano" : '' }}? I pagamenti registrati a mano restano.">Elimina</button>
                                    @endcan
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </details>
    @endif
</div>
