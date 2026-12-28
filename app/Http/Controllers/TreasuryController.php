<?php

namespace App\Http\Controllers;

use App\Models\BankTransfer;
use App\Models\Media;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Throwable;

class TreasuryController extends Controller
{
    public function transactions()
    {
        return view('treasury.transactions');
    }

    public function import()
    {
        return view('treasury.import');
    }

    public function transfers()
    {
        return view('treasury.transfers');
    }

    public function createTransfer()
    {
        return view('treasury.transfer-form', ['transfer' => null]);
    }

    public function editTransfer(BankTransfer $transfer)
    {
        Gate::authorize('update', $transfer);

        return view('treasury.transfer-form', ['transfer' => $transfer]);
    }

    public function deleteTransfer(BankTransfer $transfer): RedirectResponse
    {
        Gate::authorize('delete', $transfer);

        $media = DB::transaction(function () use ($transfer) {
            $media = $transfer->media()->get();
            $transfer->media()->delete();
            $transfer->delete();

            return $media;
        });

        // Come per le fatture: i file si tolgono solo a eliminazione riuscita
        $media->each(function (Media $file): void {
            try {
                $file->deleteStoredFilesIfPresentOrFail();
            } catch (Throwable $exception) {
                report($exception);
            }
        });

        return back()->with('success', 'Bonifico eliminato con successo!');
    }
}
