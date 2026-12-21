<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('decommissionings', function (Blueprint $table) {
            $table->boolean('rework')->default(false)->after('status');
            $table->text('note_progetto')->nullable()->after('note_permesso');
        });
    }

    public function down(): void
    {
        Schema::table('decommissionings', function (Blueprint $table) {
            $table->dropColumn(['rework', 'note_progetto']);
        });
    }
};
