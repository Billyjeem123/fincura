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
            // Metrics for Liveness and Identity Matching
            $table->decimal('liveness_score', 5, 2)->nullable()->after('verification_mode');
            $table->decimal('match_score', 5, 2)->nullable()->after('liveness_score');

            // Network and Geo-location data from IPInfo
            $table->string('ip_address', 45)->nullable()->after('zipcode');
            $table->string('isp')->nullable()->after('ip_address');
            $table->string('city', 100)->nullable()->after('user_location_name');
            $table->string('region', 100)->nullable()->after('city');

            // Helpful for quick debugging without parsing JSON
            $table->string('first_name')->nullable()->after('user_id');
            $table->string('last_name')->nullable()->after('first_name');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('kyc', function (Blueprint $table) {
            $table->dropColumn([
                'liveness_score',
                'match_score',
                'ip_address',
                'isp',
                'city',
                'region',
                'first_name',
                'last_name'
            ]);
        });
    }
};
