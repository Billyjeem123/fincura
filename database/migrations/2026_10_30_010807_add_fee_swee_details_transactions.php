<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('transaction_logs', function (Blueprint $table) {
            $table->text('fee_sweep_error')->nullable()->after('fee_sweep_status');
            $table->unsignedSmallInteger('fee_sweep_attempts')->default(0)->after('fee_sweep_error');
            $table->json('fee_sweep_meta')->nullable()->after('fee_sweep_attempts');

            $table->index('fee_sweep_status');   // the retry job filters on this
        });
    }

    public function down(): void
    {
        Schema::table('transaction_logs', function (Blueprint $table) {
            $table->dropIndex(['fee_sweep_status']);
            $table->dropColumn(['fee_sweep_error', 'fee_sweep_attempts', 'fee_sweep_meta']);
        });
    }
};
