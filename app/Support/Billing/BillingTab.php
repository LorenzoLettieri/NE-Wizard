<?php

namespace App\Support\Billing;

use App\Models\User;

/**
 * Le schede della Fatturazione, con i nomi e nell'ordine scelti da chi le usa.
 */
enum BillingTab: string
{
    case Import = 'importa';
    case Issued = 'emesse';
    case Received = 'ricevute';
    case Dues = 'scadenze';
    case CashFlow = 'entrate-uscite';
    case Recurring = 'voci-ricorrenti';
    case Transactions = 'movimenti';
    case Transfers = 'bonifici';
    case Analysis = 'analisi';
    case Year = 'fatturato-costi';
    case Contacts = 'rubrica';
    case Company = 'azienda';

    public function label(): string
    {
        return match ($this) {
            self::Import => 'Importa',
            self::Issued => 'Emesse',
            self::Received => 'Ricevute',
            self::Dues => 'Scadenze fatture',
            self::CashFlow => 'Entrate e uscite',
            self::Recurring => 'Voci ricorrenti',
            self::Transactions => 'Movimenti banca',
            self::Transfers => 'Bonifici',
            self::Analysis => 'Analisi',
            self::Year => 'Fatturato e costi',
            self::Contacts => 'Rubrica',
            self::Company => 'Dati azienda',
        };
    }

    /** Componente Livewire che riempie la scheda */
    public function component(): string
    {
        return match ($this) {
            self::Import => 'billing.import-tab',
            self::Issued => 'billing.issued-tab',
            self::Received => 'billing.received-tab',
            self::Dues => 'billing.dues-tab',
            self::CashFlow => 'billing.cash-flow-tab',
            self::Recurring => 'billing.recurring-tab',
            self::Transactions => 'billing.transactions-tab',
            self::Transfers => 'billing.transfers-tab',
            self::Analysis => 'billing.analysis-tab',
            self::Year => 'billing.year-tab',
            self::Contacts => 'billing.contacts-tab',
            self::Company => 'billing.company-tab',
        };
    }

    /** Titolo del manuale che spiega la scheda */
    public function helpId(): string
    {
        return match ($this) {
            self::Import => 'manuale-3',
            self::Issued => 'manuale-8',
            self::Received => 'manuale-11',
            self::Dues => 'manuale-9',
            self::CashFlow => 'manuale-14',
            self::Recurring => 'manuale-15',
            self::Transactions => 'manuale-17',
            self::Transfers => 'manuale-19',
            self::Analysis => 'manuale-20',
            self::Year => 'manuale-23',
            self::Contacts => 'manuale-24',
            self::Company => 'manuale-25',
        };
    }

    /** I movimenti della banca mostrano anche gli stipendi: servono i permessi della tesoreria */
    public function isOpenTo(User $user): bool
    {
        return $user->canAccessInvoices() && match ($this) {
            self::Import => $user->canImportInvoices() || $user->canEditTreasury(),
            self::Issued, self::Received, self::Dues, self::Year, self::Contacts => true,
            self::CashFlow, self::Recurring, self::Transactions, self::Transfers, self::Analysis => $user->canViewTreasury(),
            self::Company => $user->canManageBillingSettings() || $user->canBackupBilling(),
        };
    }

    /** @return list<self> */
    public static function openTo(User $user): array
    {
        return array_values(array_filter(self::cases(), fn (self $tab) => $tab->isOpenTo($user)));
    }

    public function url(): string
    {
        return route('fatturazione.tab', $this);
    }
}
