<?php


use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('transaction_logs', function (Blueprint $table) {
            $table->index(
                ['created_at', 'status', 'type', 'provider', 'amount'],
                'idx_tx_analytics_composite'
            );
        });
    }

    public function down(): void
    {
        Schema::table('transaction_logs', function (Blueprint $table) {
            $table->dropIndex('idx_tx_analytics_composite');
        });
    }
};
