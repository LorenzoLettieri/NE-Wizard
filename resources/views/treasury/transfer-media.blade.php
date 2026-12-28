@forelse ($row->media as $media)
    <a href="{{ route('media.download', $media) }}" target="_blank" class="btn btn-sm btn-outline-primary" title="{{ $media->file_name }}" aria-label="Scarica {{ $media->file_name }}"><i class="bi bi-download"></i></a>
@empty
    -
@endforelse
