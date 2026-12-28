<?php

namespace App\Http\Controllers;

use App\Models\BillingContact;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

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
}
