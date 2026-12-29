@props(['tiles'])

{{-- Riquadri con un numero in evidenza. tiles: [[etichetta, valore, nota?, classe?]] --}}
<div class="row g-3 mb-4">
    @foreach ($tiles as $tile)
        <div class="col-12 col-sm-6 col-lg">
            <div class="card border-0 shadow-sm h-100"><div class="card-body">
                <div class="small text-body-secondary">{{ $tile[0] }}</div>
                <div class="fs-4 fw-bold text-break {{ $tile[3] ?? '' }}">{{ $tile[1] }}</div>
                @if (! empty($tile[2])) <div class="small text-body-secondary">{{ $tile[2] }}</div> @endif
            </div></div>
        </div>
    @endforeach
</div>
