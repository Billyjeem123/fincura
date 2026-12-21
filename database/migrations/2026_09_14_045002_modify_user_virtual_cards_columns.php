<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_virtual_cards', function (Blueprint $table) {
            $table->string('card_id', 255)->nullable()->change();
            $table->string('card_status', 255)->nullable()->change();
            $table->string('name', 255)->nullable()->change();
            $table->string('brand', 255)->nullable()->change();
            $table->string('type', 255)->nullable()->change();
            $table->string('reference', 255)->nullable()->change();
            $table->string('status', 255)->nullable()->change();
            $table->string('customer_id', 255)->nullable()->change();
            $table->string('provider_user_id', 255)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('user_virtual_cards', function (Blueprint $table) {
            $table->string('card_id', 191)->nullable(false)->change();
            $table->string('card_status', 191)->nullable()->change();
            $table->string('name', 191)->nullable()->change();
            $table->string('brand', 191)->nullable()->change();
            $table->string('type', 191)->nullable()->change();
            $table->string('reference', 191)->nullable()->change();
            $table->string('status', 191)->nullable(false)->default('pending')->change();
            $table->string('customer_id', 191)->nullable()->change();
            $table->string('provider_user_id', 191)->nullable()->change();
        });
    }
};
