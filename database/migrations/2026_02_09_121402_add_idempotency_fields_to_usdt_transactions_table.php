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
        Schema::table('usdt_transactions', function (Blueprint $table) {
            $table->string('idempotency_key')->nullable()->unique()->after('reference');
            $table->string('status')->default('completed')->after('action'); // pending, completed, failed, failed_exception
            $table->json('response_data')->nullable()->after('description');
            $table->text('failure_reason')->nullable()->after('response_data');
            $table->string('to_address')->nullable()->after('usdt_wallet_id');

            $table->index('idempotency_key');
            $table->index('status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('usdt_transactions', function (Blueprint $table) {
            $table->dropIndex(['idempotency_key']);
            $table->dropIndex(['status']);
            $table->dropColumn([
                'idempotency_key',
                'status',
                'response_data',
                'failure_reason',
                'to_address'
            ]);
        });
    }
};
