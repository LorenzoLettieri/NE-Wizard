@php
    use App\Domain\Billing\Cents;
@endphp
<div>
    @if ($errorMessage)
        <div class="alert alert-warning" role="alert">{{ $errorMessage }}</div>
    @endif
    @if ($total > 0)
        <div class="card border-0 shadow-sm mb-4">
            <div class="card-body">
                <h2 class="h5">Abbinamenti proposti <span class="badge rounded-pill text-bg-secondary">{{ $total }}</span></h2>
                <p class="small text-body-secondary">
                    Le fatture già spuntate sono citate nella causale, con cliente e importo giusti; i bonifici hanno lo stesso importo e una data vicina.
                    Gli altri coincidono solo per l'importo: controllali prima di confermare.
                </p>
                <div class="overflow-auto" style="max-height: 50vh">
                    <table class="table table-sm align-middle mb-0">
                        <thead><tr><th></th><th>Movimento</th><th class="text-end">Importo</th><th>Corrisponde a</th></tr></thead>
                        <tbody>
                            @foreach ($invoices as $id => $proposal)
                                @php $transaction = $transactions[$id]; @endphp
                                <tr wire:key="proposal-f{{ $id }}">
                                    <td><input type="checkbox" class="form-check-input" wire:model="selected" value="f{{ $id }}" id="proposal-f{{ $id }}"></td>
                                    <td><label for="proposal-f{{ $id }}" class="text-break">{{ $transaction->booked_on->format('d/m/Y') }} · {{ \Illuminate\Support\Str::limit($transaction->description, 140) }}</label></td>
                                    <td class="text-end text-nowrap">{{ Cents::format($transaction->cents()) }}</td>
                                    <td>
                                        @foreach (array_keys($proposal->dues) as $dueId)
                                            <div>Fattura {{ $dues[$dueId]->invoice->number }} · {{ $dues[$dueId]->invoice->counterparty_name }}</div>
                                        @endforeach
                                        @unless ($proposal->isStrong) <span class="badge rounded-pill text-bg-warning">Solo importo</span> @endunless
                                    </td>
                                </tr>
                            @endforeach
                            @foreach ($transfers as $transferId => $transactionId)
                                @php $transaction = $transactions[$transactionId]; $transfer = $transferModels[$transferId]; @endphp
                                <tr wire:key="proposal-b{{ $transferId }}">
                                    <td><input type="checkbox" class="form-check-input" wire:model="selected" value="b{{ $transferId }}" id="proposal-b{{ $transferId }}"></td>
                                    <td><label for="proposal-b{{ $transferId }}" class="text-break">{{ $transaction->booked_on->format('d/m/Y') }} · {{ \Illuminate\Support\Str::limit($transaction->description, 140) }}</label></td>
                                    <td class="text-end text-nowrap">{{ Cents::format($transaction->cents()) }}</td>
                                    <td>Bonifico a {{ $transfer->beneficiary_name }} del {{ $transfer->ordered_on->format('d/m/Y') }}</td>
                                </tr>
                            @endforeach
                            @foreach ($expenses as $transactionId => $expense)
                                @php $transaction = $transactions[$transactionId]; @endphp
                                <tr wire:key="proposal-s{{ $transactionId }}">
                                    <td><input type="checkbox" class="form-check-input" wire:model="selected" value="s{{ $transactionId }}" id="proposal-s{{ $transactionId }}"></td>
                                    <td><label for="proposal-s{{ $transactionId }}" class="text-break">{{ $transaction->booked_on->format('d/m/Y') }} · {{ \Illuminate\Support\Str::limit($transaction->description, 140) }}</label></td>
                                    <td class="text-end text-nowrap">{{ Cents::format($transaction->cents()) }}</td>
                                    <td>
                                        {{ $expense['recurring'] ? "Voce ricorrente: {$expense['recurring']->name}" : "Spesa prevista: {$expense['planned']->description}" }}
                                        <span class="badge rounded-pill text-bg-warning">Solo importo</span>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3">
                    <span class="small text-body-secondary">{{ $hidden > 0 ? "Altre {$hidden} proposte compariranno dopo la conferma di queste." : '' }}</span>
                    <button type="button" class="btn btn-success" wire:click="confirm" wire:loading.attr="disabled" wire:target="confirm">Conferma i selezionati</button>
                </div>
            </div>
        </div>
    @endif
</div>
