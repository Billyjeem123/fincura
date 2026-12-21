<?php


use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('admin_activity_logs', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('activity');
            $table->text('description')->nullable();

            $table->text('page_url')->nullable();
            $table->json('properties')->nullable();

            $table->string('ip_address', 45)->nullable(); // supports IPv4 & IPv6
            $table->text('user_agent')->nullable();

            $table->timestamps();

            // Optional FK (recommended if admins table exists)
            $table->foreign('user_id')
                ->references('id')
                ->on('admins')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_activity_logs');
    }
};
