<?php

namespace App\Http\Controllers;

use App\Exports\InvoicesExport;
use App\Models\Invoice;
use App\Services\Billing\InvoiceWriter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;

class InvoiceController extends Controller
{
    public function index()
    {
        return view('invoices.index');
    }

    public function create()
    {
        Gate::authorize('create', Invoice::class);

        return view('invoices.create');
    }

    public function edit(Invoice $invoice)
    {
        Gate::authorize('update', $invoice);

        return view('invoices.edit', ['invoice' => $invoice]);
    }

    public function dues(Request $request)
    {
        return view('invoices.dues', [
            'direction' => $request->query('direzione') === 'ricevute' ? Invoice::RECEIVED : Invoice::ISSUED,
        ]);
    }

    public function import(Request $request)
    {
        // Come per i decommissioning: l'import richiede anche il permesso di modifica
        abort_unless($request->user()->canImportInvoices(), 403);

        return view('invoices.import');
    }

    public function download(Request $request)
    {
        $validated = $request->validate([
            'start' => ['required', 'date'],
            'end' => ['required', 'date', 'after_or_equal:start'],
            'direction' => ['nullable', Rule::in(array_keys(Invoice::DIRECTIONS))],
        ]);
        $start = Carbon::parse($validated['start'])->toDateString();
        $end = Carbon::parse($validated['end'])->toDateString();

        return Excel::download(new InvoicesExport($start, $end, $validated['direction'] ?? null), "fatture_{$start}_{$end}.xlsx");
    }

    public function delete(Invoice $invoice, InvoiceWriter $writer): RedirectResponse
    {
        Gate::authorize('delete', $invoice);

        $writer->delete($invoice);

        return back()->with('success', $invoice->documentLabel()." {$invoice->number} eliminata con successo!");
    }
}
