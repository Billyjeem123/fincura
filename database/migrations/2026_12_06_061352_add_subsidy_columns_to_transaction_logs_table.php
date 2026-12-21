<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transaction_logs', function (Blueprint $table) {
            $table->string('subsidy_status', 64)->nullable()->after('fee_sweep_reference');
            $table->string('subsidy_reference', 191)->nullable()->after('subsidy_status');
            $table->decimal('subsidy_amount', 12, 2)->default(0.00)->after('subsidy_reference');
            $table->text('subsidy_error')->nullable()->after('subsidy_amount');
            $table->longText('subsidy_meta')->nullable()->after('subsidy_error');
            $table->timestamp('subsidized_at')->nullable()->after('subsidy_meta');

            $table->index('subsidy_status', 'transaction_logs_subsidy_status_index');
            $table->index('subsidy_reference', 'transaction_logs_subsidy_reference_index');
            $table->index('transaction_reference', 'transaction_logs_transaction_reference_index');
        });
    }

    public function down(): void
    {
        Schema::table('transaction_logs', function (Blueprint $table) {
            $table->dropIndex('transaction_logs_subsidy_status_index');
            $table->dropIndex('transaction_logs_subsidy_reference_index');
            $table->dropIndex('transaction_logs_transaction_reference_index');

            $table->dropColumn([
                'subsidy_status',
                'subsidy_reference',
                'subsidy_amount',
                'subsidy_error',
                'subsidy_meta',
                'subsidized_at',
            ]);
        });
    }
};
