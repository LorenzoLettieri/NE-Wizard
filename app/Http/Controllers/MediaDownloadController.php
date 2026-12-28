<?php

namespace App\Http\Controllers;

use App\Models\Decommissioning;
use App\Models\Gbx;
use App\Models\BankTransfer;
use App\Models\Invoice;
use App\Models\Media;
use App\Models\PermessoEnte;
use App\Models\Work;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MediaDownloadController extends Controller
{
    public function __invoke(Request $request, Media $media): StreamedResponse
    {
        $mediable = $media->mediable;

        abort_if($mediable === null, 404);

        $this->authorizeDownload($request, $mediable);

        try {
            $disk = $media->ensurePrivateAvailability();
        } catch (RuntimeException $exception) {
            report($exception);

            abort(500, 'Unable to prepare media for download.');
        }

        abort_if($disk === null, 404);

        $storage = Storage::disk($disk);
        $headers = [
            'Content-Length' => (string) $storage->size($media->file_path),
        ];

        if ($media->mime_type) {
            $headers['Content-Type'] = $media->mime_type;
        }

        return response()->streamDownload(function () use ($storage, $media): void {
            $stream = $storage->readStream($media->file_path);

            if ($stream === false) {
                throw new RuntimeException("Unable to stream media [{$media->id}] from disk.");
            }

            try {
                while (! feof($stream)) {
                    echo fread($stream, 1024 * 1024);

                    if (ob_get_level() > 0) {
                        ob_flush();
                    }

                    flush();
                }
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        }, $media->file_name, $headers);
    }

    private function authorizeDownload(Request $request, mixed $mediable): void
    {
        $user = $request->user();

        abort_unless($user, 401);

        $authorized = match (true) {
            $mediable instanceof Work => $user->can('view', $mediable),
            $mediable instanceof Gbx => $user->can('view', $mediable),
            $mediable instanceof PermessoEnte => $user->can('view', $mediable),
            $mediable instanceof Decommissioning => $user->can('view', $mediable),
            $mediable instanceof Invoice => $user->can('view', $mediable),
            $mediable instanceof BankTransfer => $user->can('view', $mediable),
            default => false,
        };

        abort_unless($authorized, 403);
    }
}
