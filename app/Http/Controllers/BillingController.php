<?php

namespace App\Http\Controllers;

use App\Services\Billing\Backup\BackupWriter;
use App\Services\Billing\BillingException;
use App\Support\Billing\BillingClock;
use App\Support\Billing\BillingTab;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class BillingController extends Controller
{
    /** La prima scheda che l'utente può aprire */
    public function index(Request $request): RedirectResponse
    {
        return redirect(BillingTab::openTo($request->user())[0]->url());
    }

    public function tab(Request $request, BillingTab $tab): View
    {
        abort_unless($tab->isOpenTo($request->user()), 403);

        return view('billing.tab', ['tab' => $tab]);
    }

    /** Conti correnti e regole dei tipi di spesa: nel prototipo erano fissi nel codice */
    public function settings(Request $request): View
    {
        abort_unless($request->user()->canEditTreasury(), 403);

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
                return redirect(BillingTab::Company->url())->with('billing.notice', ["Copia non salvata: {$exception->getMessage()}", true]);
            }

            throw $exception;
        }

        Log::info('Copia della Fatturazione scaricata', ['user_id' => $request->user()->id] + $result);

        return response()->download($path, 'Copia dati NEwizard '.BillingClock::today()->format('Y-m-d').'.zip', ['Content-Type' => 'application/zip', 'Cache-Control' => 'no-store'])->deleteFileAfterSend();
    }
}
