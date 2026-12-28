<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tabelle della Fatturazione, fase 1: rubrica, fatture, rate, incassi e dati dell'azienda.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_contacts', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('role', 20)->default('cliente');
            $table->string('vat_number', 30)->nullable()->index();
            $table->string('tax_code', 30)->nullable()->index();
            $table->string('address')->nullable();
            $table->string('postal_code', 10)->nullable();
            $table->string('city')->nullable();
            $table->string('province', 2)->nullable();
            $table->string('country', 2)->default('IT');
            $table->string('sdi_code', 7)->nullable();
            $table->string('pec')->nullable();
            $table->string('phone', 50)->nullable();
            $table->text('notes')->nullable();
            // Impresa di NEwizard corrispondente: il contatto resta anche se l'impresa viene eliminata
            $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->string('direction', 10)->index();
            $table->string('document_type', 4)->default('TD01');
            $table->string('number', 50);
            $table->date('issued_on')->index();
            $table->foreignId('billing_contact_id')->constrained()->restrictOnDelete();
            // Dati della controparte al momento della fattura: la rubrica può cambiare dopo
            $table->string('counterparty_name');
            $table->string('counterparty_vat', 30)->nullable();
            $table->decimal('taxable_amount', 12, 2)->nullable();
            $table->decimal('vat_amount', 12, 2)->nullable();
            $table->decimal('withholding_amount', 12, 2)->default(0);
            $table->decimal('total_amount', 12, 2);
            $table->decimal('payable_amount', 12, 2);
            $table->string('vat_code', 10)->nullable();
            $table->boolean('split_payment')->default(false);
            $table->text('description')->nullable();
            $table->string('source', 20)->default('manuale');
            $table->string('source_file')->nullable();
            $table->foreignId('credited_invoice_id')->nullable()->constrained('invoices')->nullOnDelete();
            $table->string('credited_invoice_number', 50)->nullable();
            $table->date('credited_invoice_date')->nullable();
            // Regole sui duplicati applicate dal database: valgono anche se due persone salvano insieme
            $table->string('dedupe_key', 191)->unique();
            $table->timestamps();
        });

        Schema::create('invoice_dues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->date('due_on')->nullable()->index();
            $table->date('expected_on')->nullable();
            $table->decimal('amount', 12, 2);
            $table->timestamps();
        });

        Schema::create('invoice_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_due_id')->constrained()->cascadeOnDelete();
            $table->decimal('amount', 12, 2);
            // Vuota solo per i dati storici di cui non si conosce la data
            $table->date('paid_on')->nullable()->index();
            $table->string('source', 20)->default('manuale');
            $table->foreignId('credit_note_id')->nullable()->constrained('invoices')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('billing_settings', function (Blueprint $table) {
            $table->id();
            $table->string('company_name')->nullable();
            $table->string('vat_number', 30)->nullable();
            $table->string('tax_code', 30)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_payments');
        Schema::dropIfExists('invoice_dues');
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('billing_contacts');
        Schema::dropIfExists('billing_settings');
    }
};
