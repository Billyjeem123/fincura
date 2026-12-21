<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('transaction_logs', function (Blueprint $table) {
            $table->string('disbursement_status', 32)->default('skipped')->nullable()->index(); // processing, completed, failed, needs_review, skipped
            $table->string('disbursement_reference', 100)->nullable()->unique(); // MUST be nullable() without default('skipped'), or the UNIQUE index will fail on the 2nd row!
            $table->unsignedTinyInteger('disbursement_attempts')->default(0);
            $table->text('disbursement_error')->nullable();
            $table->json('disbursement_meta')->nullable();
            $table->timestamp('disbursed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('transaction_logs', function (Blueprint $table) {
            $table->dropColumn([
                'disbursement_status',
                'disbursement_reference',
                'disbursement_attempts',
                'disbursement_error',
                'disbursement_meta',
                'disbursed_at',
            ]);
        });
    }
};
