<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('virtual_cards', function (Blueprint $table) {
            $table->string('type', 255)->nullable()->change();
            $table->string('card_id', 255)->nullable()->change();
            $table->string('security_code', 255)->nullable()->change();
            $table->string('expiration', 255)->nullable()->change();
            $table->string('currency', 255)->nullable()->change();
            $table->string('status', 255)->nullable()->change();
            $table->string('title', 255)->nullable()->change();
            $table->string('color', 255)->nullable()->change();
            $table->string('name', 255)->nullable()->change();
            $table->string('brand', 255)->nullable()->change();
            $table->string('mask', 255)->nullable()->change();
            $table->string('number', 255)->nullable()->change();
            $table->string('owner_id', 255)->nullable()->change();
            $table->string('last_used_on', 255)->nullable()->change();
            $table->string('billing_address', 255)->nullable()->change();
            $table->string('billing_city', 255)->nullable()->change();
            $table->string('billing_state', 255)->nullable()->change();
            $table->string('billing_zip_code', 255)->nullable()->change();
            $table->string('billing_country', 255)->nullable()->change();

            $table->string('first_name', 255)->nullable()->change();
            $table->string('last_name', 255)->nullable()->change();
            $table->string('email', 255)->nullable()->change();
            $table->string('phone', 255)->nullable()->change();
            $table->string('country', 255)->nullable()->change();
            $table->string('state', 255)->nullable()->change();
            $table->string('customerId', 255)->nullable()->change();
            $table->string('city', 255)->nullable()->change();
            $table->string('provider', 255)->nullable()->change();
            $table->string('zip_code', 255)->nullable()->change();
            $table->string('id_number', 255)->nullable()->change();
            $table->string('provider_user_id', 255)->nullable()->change();
            $table->string('card_status', 255)->nullable()->change();
            $table->string('reference', 255)->nullable()->change();
            $table->string('customer_id', 255)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('virtual_cards', function (Blueprint $table) {
            $table->string('type', 191)->nullable(false)->default('eversend')->change();
            $table->string('card_id', 191)->nullable()->change();
            $table->string('security_code', 191)->nullable()->change();
            $table->string('expiration', 191)->nullable()->change();
            $table->string('currency', 191)->nullable()->change();
            $table->string('status', 191)->nullable()->change();
            $table->string('title', 191)->nullable()->change();
            $table->string('color', 191)->nullable()->change();
            $table->string('name', 191)->nullable()->change();
            $table->string('brand', 191)->nullable()->change();
            $table->string('mask', 191)->nullable()->change();
            $table->string('number', 191)->nullable()->change();
            $table->string('owner_id', 191)->nullable()->change();
            $table->string('last_used_on', 191)->nullable()->change();
            $table->string('billing_address', 191)->nullable()->change();
            $table->string('billing_city', 191)->nullable()->change();
            $table->string('billing_state', 191)->nullable()->change();
            $table->string('billing_zip_code', 191)->nullable()->change();
            $table->string('billing_country', 191)->nullable()->change();

            $table->string('first_name', 100)->nullable(false)->change();
            $table->string('last_name', 101)->nullable(false)->change();
            $table->string('email', 191)->nullable(false)->change();
            $table->string('phone', 20)->nullable(false)->change();
            $table->string('country', 2)->nullable(false)->change();
            $table->string('state', 191)->nullable(false)->change();
            $table->string('customerId', 191)->nullable()->change();
            $table->string('city', 191)->nullable(false)->change();
            $table->string('provider', 191)->nullable()->change();
            $table->string('zip_code', 191)->nullable(false)->change();
            $table->string('id_number', 191)->nullable(false)->change();
            $table->string('provider_user_id', 191)->nullable()->change();
            $table->string('card_status', 191)->nullable()->change();
            $table->string('reference', 191)->nullable()->change();
            $table->string('customer_id', 191)->nullable()->change();
        });
    }
};
