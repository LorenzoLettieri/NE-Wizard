<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Il tasso di mora cambia ogni semestre: ogni riga vale fino alla successiva
        Schema::create('late_interest_rates', function (Blueprint $table) {
            $table->id();
            $table->date('valid_from')->unique();
            $table->decimal('rate', 5, 2);
            $table->timestamps();
        });

        Schema::table('billing_settings', function (Blueprint $table) {
            $table->decimal('inflation_rate', 5, 2)->nullable()->after('tax_code');
            // Valori di partenza della simulazione del prelievo soci: si cambiano dalla pagina
            $table->unsignedTinyInteger('owners_count')->default(2);
            $table->decimal('owners_net_yearly', 12, 2)->default(25000);
            $table->decimal('owners_vat_rate', 5, 2)->default(22);
            $table->decimal('owners_tax_rate', 5, 2)->default(28.82);
            $table->decimal('owners_withholding_rate', 5, 2)->default(26);
            $table->decimal('owners_missing_reserve', 12, 2)->default(10000);
            $table->decimal('owners_minimum_cash', 12, 2)->default(20000);
        });
    }

    public function down(): void
    {
        Schema::table('billing_settings', function (Blueprint $table) {
            $table->dropColumn([
                'inflation_rate', 'owners_count', 'owners_net_yearly', 'owners_vat_rate', 'owners_tax_rate',
                'owners_withholding_rate', 'owners_missing_reserve', 'owners_minimum_cash',
            ]);
        });

        Schema::dropIfExists('late_interest_rates');
    }
};
