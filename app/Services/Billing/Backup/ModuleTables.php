<?php

namespace App\Services\Billing\Backup;

use App\Models\BankTransfer;
use App\Models\Invoice;

/**
 * Le tabelle della Fatturazione, nell'ordine in cui si possono riscrivere: prima quelle a cui le altre rimandano.
 */
final class ModuleTables
{
    /** Tabella => nome da mostrare; null per quelle che interessano solo insieme a un'altra */
    public const LABELS = [
        'billing_settings' => null,
        'billing_contacts' => 'Contatti',
        'invoices' => 'Fatture',
        'invoice_dues' => null,
        'expense_categories' => 'Categorie di spesa',
        'expense_category_rules' => null,
        'bank_accounts' => 'Conti',
        'bank_statements' => 'Estratti conto',
        'bank_transactions' => 'Movimenti della banca',
        'invoice_payments' => 'Pagamenti delle fatture',
        'bank_transfers' => 'Bonifici',
        'recurring_expenses' => 'Spese ricorrenti',
        'recurring_expense_months' => null,
        'planned_expenses' => 'Spese programmate',
        'late_interest_rates' => 'Tassi di mora',
    ];

    /** Tabelle con un IBAN cifrato */
    public const WITH_IBAN = ['billing_contacts', 'bank_accounts', 'bank_transfers'];

    /** Rimandi al resto di NEwizard: se la riga non c'è più il dato resta, senza collegamento */
    public const OUTSIDE_REFERENCES = ['company_id' => 'companies', 'user_id' => 'users'];

    /** Tipo di allegato => cartella sul disco privato */
    public const MEDIA_DIRECTORIES = [
        Invoice::class => 'invoices_media',
        BankTransfer::class => 'bank_transfers_media',
    ];
}
