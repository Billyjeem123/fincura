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
            // Identity Verification Core
            $table->string('bv_number')->nullable()->after('user_id');
            $table->string('bv_customer_id')->nullable();

            // Personal Information
            $table->string('bv_first_name')->nullable();
            $table->string('bv_last_name')->nullable();
            $table->string('bv_middle_name')->nullable();
            $table->string('bv_gender')->nullable();
            $table->string('bv_dob')->nullable();
            $table->string('bv_marital_status')->nullable();

            // Contact Details
            $table->string('bv_phone_1')->nullable();
            $table->string('bv_phone_2')->nullable();
            $table->string('bv_email')->nullable();

            // Location and Origin
            $table->string('bv_lga_of_origin')->nullable();
            $table->string('bv_state_of_origin')->nullable();
            $table->string('bv_lga_of_residence')->nullable();
            $table->string('bv_state_of_residence')->nullable();
            $table->text('bv_residential_address')->nullable();
            $table->string('bv_nationality')->nullable();

            // Bank and Security Info
            $table->string('bv_enrollment_bank')->nullable();
            $table->string('bv_watch_listed')->default('NO');
            $table->text('bv_image_url')->nullable();

            // Tracking Metadata
            $table->index('bv_number'); // Added for faster lookups
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('kyc', function (Blueprint $table) {
            $table->dropColumn([
                'bv_number',
                'bv_customer_id',
                'bv_first_name',
                'bv_last_name',
                'bv_middle_name',
                'bv_gender',
                'bv_dob',
                'bv_marital_status',
                'bv_phone_1',
                'bv_phone_2',
                'bv_email',
                'bv_lga_of_origin',
                'bv_state_of_origin',
                'bv_lga_of_residence',
                'bv_state_of_residence',
                'bv_residential_address',
                'bv_nationality',
                'bv_enrollment_bank',
                'bv_watch_listed',
                'bv_image_url'
            ]);
        });
    }
};
