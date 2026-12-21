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
        Schema::create('virtual_card_deletion_requests', function (Blueprint $table) {
            $table->id(); // BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY

            $table->unsignedBigInteger('virtual_card_id');
            $table->unsignedBigInteger('user_id');

            $table->text('reason')->nullable();

            $table->enum('status', ['pending', 'approved', 'rejected', 'processed'])
                ->default('pending');

            $table->timestamp('requested_at')->useCurrent();
            $table->timestamp('reviewed_at')->nullable();

            $table->unsignedBigInteger('reviewed_by')->nullable(); // admin id
            $table->text('admin_note')->nullable();


            $table->timestamps();

            // Indexes
            $table->index('virtual_card_id', 'idx_virtual_card');
            $table->index('user_id', 'idx_user');
            $table->index('status', 'idx_status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('virtual_card_deletion_requests');
    }
};
