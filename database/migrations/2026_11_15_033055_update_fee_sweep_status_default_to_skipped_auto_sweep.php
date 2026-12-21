<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('transaction_logs', function (Blueprint $table) {
            $table->string('fee_sweep_status')->default('skipped_auto_sweep')->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('transaction_logs', function (Blueprint $table) {
            // Revert back to your previous default (e.g., null or uninitiated) if rolled back
            $table->string('fee_sweep_status')->default(null)->nullable()->change();
        });
    }
};
