<?php

namespace App\Http\Controllers;

use App\Models\BillingContact;
use App\Services\Billing\Backup\BackupWriter;
use App\Services\Billing\BillingException;
use App\Support\Billing\BillingClock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class BillingController extends Controller
{
    public function contacts()
    {
        return view('billing.contacts');
    }

    public function deleteContact(BillingContact $contact): RedirectResponse
    {
        Gate::authorize('delete', $contact);

        if ($contact->invoices()->exists()) {
            return back()->withErrors([
                'contact' => "{$contact->name} ha fatture registrate: il contatto non si può eliminare finché esistono.",
            ]);
        }

        $contact->delete();

        return back()->with('success', 'Contatto eliminato con successo!');
    }

    public function settings(Request $request)
    {
        abort_unless($request->user()->canManageBillingSettings(), 403);

        return view('billing.settings');
    }

    public function downloadBackup(Request $request, BackupWriter $writer): BinaryFileResponse|RedirectResponse
    {
        abort_unless($request->user()->canBackupBilling(), 403);
        set_time_limit(300);
        $path = (string) tempnam(sys_get_temp_dir(), 'copia');

        try {
            $result = $writer->write($path);
        } catch (Throwable $exception) {
            @unlink($path);

            if ($exception instanceof BillingException) {
                return back()->withErrors(['backup' => $exception->getMessage()]);
            }

            throw $exception;
        }

        Log::info('Copia della Fatturazione scaricata', ['user_id' => $request->user()->id] + $result);

        return response()->download($path, 'copia_fatturazione_'.BillingClock::today()->format('Y-m-d').'.zip', ['Content-Type' => 'application/zip', 'Cache-Control' => 'no-store'])->deleteFileAfterSend();
    }
}
