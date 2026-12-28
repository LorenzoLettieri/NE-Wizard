<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tabelle della Fatturazione, fase 2: conti, estratti conto, movimenti, bonifici e categorie di spesa.
 *
 * Gli IBAN sono cifrati, quindi non si possono cercare: iban_hash serve a trovare quelli uguali.
 */
return new class extends Migration
{
    /** Punto di partenza, modificabile dalle impostazioni: nome => [costo fisso, investimento, testi da cercare] */
    private const CATEGORIES = [
        'Stipendi' => [true, false, ['STIPEND']],
        'Tasse e contributi (F24)' => [true, false, ['F24']],
        'Affitto' => [true, false, ['AFFITTO', 'LOCAZIONE']],
        'Pagamenti istantanei' => [false, false, ['DISP DI PAGAM']],
        'Collaboratori e fornitori' => [false, false, ['VS DISP']],
        'Fondi comuni' => [false, true, ['QUOTE FONDI']],
        'Auto' => [true, false, ['LEASING', 'NOLEGGIO']],
        'Assicurazioni' => [true, false, ['ASSICURAZ']],
        'Acquisti online' => [false, false, ['AMAZON']],
        'Spese bancarie' => [true, false, ['COMMISSION', 'CANONE', 'BOLLI', 'INTERESSI']],
        'Carte, PayPal e contanti' => [false, false, ['CARTA', 'PAYPAL', 'BANCOMAT', 'PAGAMENTO POS']],
    ];

    public function up(): void
    {
        Schema::create('expense_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            // Si paga anche se il lavoro cala: conta per l'autonomia sui soli costi fissi
            $table->boolean('is_fixed_cost')->default(false);
            // Un investimento sposta denaro ma non è un costo
            $table->boolean('is_investment')->default(false);
            $table->timestamps();
        });

        Schema::create('expense_category_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expense_category_id')->constrained()->cascadeOnDelete();
            $table->string('contains', 100);
            // Vale la prima regola che corrisponde
            $table->unsignedInteger('position')->default(0)->index();
            $table->timestamps();
        });

        Schema::create('bank_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->text('iban')->nullable();
            $table->string('iban_hash', 64)->nullable()->unique();
            // Saldo scritto a mano: si usa solo finché nessun estratto conto ne contiene uno
            $table->decimal('manual_balance', 12, 2)->nullable();
            $table->date('manual_balance_on')->nullable();
            $table->timestamps();
        });

        Schema::create('bank_statements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_account_id')->constrained()->cascadeOnDelete();
            $table->string('file_name');
            $table->date('period_from');
            $table->date('period_to');
            $table->decimal('opening_balance', 12, 2)->nullable();
            $table->decimal('closing_balance', 12, 2)->nullable();
            $table->date('closing_on')->nullable()->index();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('bank_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bank_statement_id')->constrained()->cascadeOnDelete();
            $table->date('booked_on')->index();
            $table->text('description');
            // Con segno: positivo in entrata, negativo in uscita
            $table->decimal('amount', 12, 2);
            $table->foreignId('expense_category_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('is_internal_transfer')->default(false);
            $table->timestamps();
            $table->index(['bank_account_id', 'booked_on', 'amount']);
        });

        Schema::create('bank_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('billing_contact_id')->nullable()->constrained()->nullOnDelete();
            $table->string('beneficiary_name');
            $table->text('iban')->nullable();
            $table->string('iban_hash', 64)->nullable()->index();
            $table->decimal('amount', 12, 2);
            $table->date('ordered_on')->index();
            $table->string('reference', 100)->nullable();
            $table->text('description')->nullable();
            $table->string('bank_status', 100)->nullable();
            $table->boolean('count_in_forecast')->default(true);
            // Un movimento esaurisce un solo bonifico
            $table->foreignId('bank_transaction_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('billing_contacts', function (Blueprint $table) {
            $table->text('iban')->nullable()->after('phone');
            $table->string('iban_hash', 64)->nullable()->after('iban')->index();
        });

        Schema::table('invoice_payments', function (Blueprint $table) {
            // Eliminare un estratto conto toglie i suoi movimenti e solo i pagamenti che ne derivano
            $table->foreignId('bank_transaction_id')->nullable()->after('credit_note_id')->constrained()->cascadeOnDelete();
        });

        $this->seedCategories();
    }

    public function down(): void
    {
        Schema::table('invoice_payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bank_transaction_id');
        });

        Schema::table('billing_contacts', function (Blueprint $table) {
            $table->dropIndex(['iban_hash']);
            $table->dropColumn(['iban', 'iban_hash']);
        });

        Schema::dropIfExists('bank_transfers');
        Schema::dropIfExists('bank_transactions');
        Schema::dropIfExists('bank_statements');
        Schema::dropIfExists('bank_accounts');
        Schema::dropIfExists('expense_category_rules');
        Schema::dropIfExists('expense_categories');
    }

    private function seedCategories(): void
    {
        $now = now();
        $position = 0;

        foreach (self::CATEGORIES as $name => [$isFixed, $isInvestment, $texts]) {
            $id = DB::table('expense_categories')->insertGetId([
                'name' => $name,
                'is_fixed_cost' => $isFixed,
                'is_investment' => $isInvestment,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            foreach ($texts as $text) {
                DB::table('expense_category_rules')->insert([
                    'expense_category_id' => $id,
                    'contains' => $text,
                    'position' => ++$position,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }
};
