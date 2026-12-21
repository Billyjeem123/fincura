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
        Schema::table('kyc', function (Blueprint $table) {

            // Score tracking
            if (!Schema::hasColumn('kyc', 'liveness_score')) {
                $table->decimal('liveness_score', 5, 2)->nullable()->after('verification_mode');
            }

            if (!Schema::hasColumn('kyc', 'match_score')) {
                $table->decimal('match_score', 5, 2)->nullable()->after('liveness_score');
            }

            // Network Forensics
            if (!Schema::hasColumn('kyc', 'ip_address')) {
                $table->string('ip_address', 45)->nullable()->after('zipcode');
            }

            if (!Schema::hasColumn('kyc', 'isp')) {
                $table->string('isp')->nullable()->after('ip_address');
            }

            if (!Schema::hasColumn('kyc', 'timezone')) {
                $table->string('timezone')->nullable()->after('isp');
            }

            if (!Schema::hasColumn('kyc', 'as_number')) {
                $table->string('as_number')->nullable()->after('timezone');
            }

            // Additional Evidence
            if (!Schema::hasColumn('kyc', 'additional_doc_url')) {
                $table->string('additional_doc_url', 500)->nullable()->after('id_back_url');
            }

            if (!Schema::hasColumn('kyc', 'region_name')) {
                $table->string('region_name')->nullable()->after('address');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('kyc', function (Blueprint $table) {
            //
        });
    }
};
