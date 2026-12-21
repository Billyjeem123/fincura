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
        Schema::table('virtual_cards', function (Blueprint $table) {
            $table->dropColumn([
                'card_id',
                'security_code',
                'expiration',
                'currency',
                'is_physical',
                'title',
                'color',
                'balance',
                'brand',
                'mask',
                'number',
                'last_used_on',
                'is_non_subscription',
                'billing_address',
                'billing_city',
                'billing_state',
                'billing_zip_code',
                'billing_country',
                'zip_code',
            ]);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('virtual_cards', function (Blueprint $table) {
            $table->string('card_id')->nullable();
            $table->string('security_code')->nullable();
            $table->string('expiration')->nullable();
            $table->string('currency')->nullable();
            $table->boolean('is_physical')->default(false);
            $table->string('title')->nullable();
            $table->string('color')->nullable();
            $table->decimal('balance', 15, 2)->default(0.00);
            $table->string('brand')->nullable();
            $table->string('mask')->nullable();
            $table->string('number')->nullable();
            $table->string('last_used_on')->nullable();
            $table->boolean('is_non_subscription')->default(false);
            $table->string('billing_address')->nullable();
            $table->string('billing_city')->nullable();
            $table->string('billing_state')->nullable();
            $table->string('billing_zip_code')->nullable();
            $table->string('billing_country')->nullable();
            $table->string('zip_code')->nullable();
        });
    }
};
