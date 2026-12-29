@php
    use App\Livewire\Billing\AnalysisTab;
@endphp
<div>
    <x-billing.notice :text="$notice" :is-error="$noticeIsError" />

    <div class="inline" style="gap: 16px; align-items: end">
        <div class="segmented" role="group" aria-label="Vista" style="flex: 1 0 100%">
            @foreach ($views as $key => $label)
                <button type="button" wire:click="show('{{ $key }}')" aria-pressed="{{ $view === $key ? 'true' : 'false' }}">{{ $label }}</button>
            @endforeach
        </div>
        @if ($hasPeriod)
            <label style="width: 170px">Dal<input type="date" min="2000-01-01" wire:model.live.debounce.500ms="from"></label>
            <label style="width: 170px">Al<input type="date" min="2000-01-01" wire:model.live.debounce.500ms="to"></label>
            <label style="width: 220px">Scelta rapida<select wire:model.live="period">
                @foreach (AnalysisTab::PERIODS as $key => $label)
                    <option value="{{ $key }}">{{ $label }}</option>
                @endforeach
            </select></label>
        @endif
    </div>

    <div wire:key="analysis-{{ $view }}">
        @if ($view === 'autonomia')
            @include('livewire.billing.analysis-runway')
        @elseif ($view === 'soci')
            @include('livewire.billing.analysis-owners')
        @elseif ($isReversed)
            <p class="negative" style="margin-top: 20px">La data «Dal» è dopo la data «Al».</p>
        @elseif ($view === 'spese')
            @include('livewire.billing.analysis-spending')
        @else
            @include('livewire.billing.analysis-parties')
        @endif
    </div>
</div>
