<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fatturazione, fase 5: i dati che servono per avere le stesse schermate usate dal cliente nel suo prototipo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_contacts', function (Blueprint $table) {
            $table->string('street_number', 20)->nullable()->after('address');
        });

        Schema::table('invoices', function (Blueprint $table) {
            // Bonifico indicato per una fattura ricevuta; di solito manca e si riconosce da nome e importo
            $table->foreignId('bank_transfer_id')->nullable()->after('credited_invoice_date')->constrained()->nullOnDelete();
        });

        Schema::table('billing_settings', function (Blueprint $table) {
            $table->string('address')->nullable();
            $table->string('street_number', 20)->nullable();
            $table->string('postal_code', 10)->nullable();
            $table->string('city')->nullable();
            $table->string('province', 2)->nullable();
            $table->string('tax_regime', 4)->default('RF01');
            $table->text('iban')->nullable();
            $table->string('iban_hash', 64)->nullable();
            // Giacenza del conto: da qui parte la previsione di "Entrate e uscite"
            $table->decimal('cash_balance', 12, 2)->nullable();
            $table->date('cash_balance_on')->nullable();
            // Un solo tasso di mora, aggiornato a mano a gennaio e a luglio
            $table->decimal('late_interest_rate', 5, 2)->nullable();
            // Vuoti: la simulazione dei soci usa le medie dei movimenti
            $table->decimal('owners_monthly_income', 12, 2)->nullable();
            $table->decimal('owners_monthly_costs', 12, 2)->nullable();
        });

        Schema::table('bank_transfers', function (Blueprint $table) {
            // Verifica del beneficiario fatta dalla banca (VOP)
            $table->boolean('payee_mismatch')->default(false)->after('bank_status');
        });

        $this->copySettings();
        $this->alignCategories();
        Schema::dropIfExists('late_interest_rates');

        Schema::table('bank_accounts', function (Blueprint $table) {
            $table->dropColumn(['manual_balance', 'manual_balance_on']);
        });

        // Il collegamento sta sul movimento: più uscite possono pagare la stessa voce
        Schema::table('bank_transactions', function (Blueprint $table) {
            $table->foreignId('recurring_expense_id')->nullable()->after('expense_category_id')->constrained()->nullOnDelete();
        });

        Schema::table('recurring_expense_months', function (Blueprint $table) {
            // Null se il mese non è stato toccato. Una scelta vale anche per i mesi dopo, fino alla successiva
            $table->boolean('is_active')->nullable()->after('month');
        });

        DB::table('recurring_expense_months')->where('skipped', true)->update(['is_active' => false]);

        foreach (DB::table('recurring_expense_months')->whereNotNull('bank_transaction_id')->get() as $month) {
            DB::table('bank_transactions')->where('id', $month->bank_transaction_id)->update(['recurring_expense_id' => $month->recurring_expense_id]);
            DB::table('recurring_expense_months')->where('id', $month->id)->update(['paid' => true]);
        }

        Schema::table('recurring_expense_months', function (Blueprint $table) {
            $table->dropForeign(['bank_transaction_id']);
            $table->dropUnique(['bank_transaction_id']);
            $table->dropColumn(['bank_transaction_id', 'skipped']);
        });

        Schema::table('recurring_expenses', function (Blueprint $table) {
            // Una voce appena aggiunta è vuota e si compila direttamente nella tabella
            $table->decimal('amount', 12, 2)->nullable()->change();
            $table->unsignedTinyInteger('day_of_month')->nullable()->change();
            $table->dropColumn(['active_from', 'active_until']);
        });

        // Che una spesa presunta sia già uscita si ricava ogni volta dai movimenti e dalle ricevute
        Schema::table('planned_expenses', function (Blueprint $table) {
            $table->dropForeign(['bank_transaction_id']);
            $table->dropUnique(['bank_transaction_id']);
            $table->dropColumn('bank_transaction_id');
        });
    }

    public function down(): void
    {
        Schema::table('planned_expenses', function (Blueprint $table) {
            $table->foreignId('bank_transaction_id')->nullable()->unique()->constrained()->nullOnDelete();
        });

        DB::table('recurring_expenses')->whereNull('amount')->update(['amount' => 0]);
        DB::table('recurring_expenses')->whereNull('day_of_month')->update(['day_of_month' => 31]);

        Schema::table('recurring_expenses', function (Blueprint $table) {
            $table->decimal('amount', 12, 2)->nullable(false)->change();
            $table->unsignedTinyInteger('day_of_month')->nullable(false)->change();
            $table->date('active_from')->default('2020-01-01');
            $table->date('active_until')->nullable();
        });

        Schema::table('recurring_expense_months', function (Blueprint $table) {
            $table->boolean('skipped')->default(false);
            $table->foreignId('bank_transaction_id')->nullable()->unique()->constrained()->nullOnDelete();
        });

        DB::table('recurring_expense_months')->where('is_active', false)->update(['skipped' => true]);

        Schema::table('recurring_expense_months', function (Blueprint $table) {
            $table->dropColumn('is_active');
        });

        Schema::table('bank_transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('recurring_expense_id');
        });

        Schema::table('bank_accounts', function (Blueprint $table) {
            $table->decimal('manual_balance', 12, 2)->nullable();
            $table->date('manual_balance_on')->nullable();
        });

        Schema::create('late_interest_rates', function (Blueprint $table) {
            $table->id();
            $table->date('valid_from')->unique();
            $table->decimal('rate', 5, 2);
            $table->timestamps();
        });

        Schema::table('bank_transfers', function (Blueprint $table) {
            $table->dropColumn('payee_mismatch');
        });

        Schema::table('billing_settings', function (Blueprint $table) {
            $table->dropColumn([
                'address', 'street_number', 'postal_code', 'city', 'province', 'tax_regime', 'iban', 'iban_hash',
                'cash_balance', 'cash_balance_on', 'late_interest_rate', 'owners_monthly_income', 'owners_monthly_costs',
            ]);
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bank_transfer_id');
        });

        Schema::table('billing_contacts', function (Blueprint $table) {
            $table->dropColumn('street_number');
        });
    }

    /** Gli stessi tipi di spesa del prototipo: le categorie già usate dai movimenti non si toccano */
    private function alignCategories(): void
    {
        DB::table('expense_categories')->where('name', 'Pagamenti istantanei')->update(['name' => 'Pagamento istantaneo, da identificare']);
        DB::table('expense_categories')->where('name', 'Affitto')
            ->whereNotExists(fn ($used) => $used->from('bank_transactions')->whereColumn('expense_category_id', 'expense_categories.id'))
            ->delete();

        // Anche le uscite senza una categoria si possono segnare come costo fisso
        if (DB::table('expense_categories')->where('name', 'Altro')->doesntExist()) {
            DB::table('expense_categories')->insert(['name' => 'Altro', 'is_fixed_cost' => false, 'is_investment' => false, 'created_at' => now(), 'updated_at' => now()]);
        }

        foreach (['Auto' => 'TOYOTA', 'Spese bancarie' => 'COMM.'] as $category => $text) {
            $rule = DB::table('expense_category_rules')
                ->whereIn('expense_category_id', DB::table('expense_categories')->where('name', $category)->select('id'))
                ->orderBy('position')->first();

            if ($rule !== null) {
                DB::table('expense_category_rules')->insert(['expense_category_id' => $rule->expense_category_id, 'contains' => $text, 'position' => $rule->position, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    /** L'ultimo tasso di mora e i saldi scritti a mano sui conti passano nella riga unica delle impostazioni */
    private function copySettings(): void
    {
        $settings = array_filter([
            'late_interest_rate' => DB::table('late_interest_rates')->orderByDesc('valid_from')->value('rate'),
            'cash_balance' => DB::table('bank_accounts')->whereNotNull('manual_balance')->sum('manual_balance') ?: null,
            'cash_balance_on' => DB::table('bank_accounts')->whereNotNull('manual_balance')->min('manual_balance_on'),
        ], fn ($value) => $value !== null);

        if ($settings === []) {
            return;
        }

        $id = DB::table('billing_settings')->orderBy('id')->value('id')
            ?? DB::table('billing_settings')->insertGetId(['created_at' => now(), 'updated_at' => now()]);

        DB::table('billing_settings')->where('id', $id)->update($settings);
    }
};
