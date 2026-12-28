<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tabelle della Fatturazione, fase 3: voci ricorrenti e spese presunte per la previsione di cassa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recurring_expenses', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->decimal('amount', 12, 2);
            // 29, 30 e 31 diventano l'ultimo giorno nei mesi più corti
            $table->unsignedTinyInteger('day_of_month');
            // Primo giorno del primo e dell'ultimo mese in cui la voce vale
            $table->date('active_from');
            $table->date('active_until')->nullable();
            $table->timestamps();
        });

        Schema::create('recurring_expense_months', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recurring_expense_id')->constrained()->cascadeOnDelete();
            // Primo giorno del mese
            $table->date('month');
            $table->boolean('skipped')->default(false);
            // Segnata a mano. Se c'è un movimento la voce è pagata comunque
            $table->boolean('paid')->default(false);
            $table->foreignId('bank_transaction_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->unique(['recurring_expense_id', 'month']);
        });

        Schema::create('planned_expenses', function (Blueprint $table) {
            $table->id();
            $table->string('description');
            $table->decimal('amount', 12, 2);
            $table->date('planned_on')->index();
            $table->boolean('is_counted')->default(true);
            $table->foreignId('bank_transaction_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('planned_expenses');
        Schema::dropIfExists('recurring_expense_months');
        Schema::dropIfExists('recurring_expenses');
    }
};
