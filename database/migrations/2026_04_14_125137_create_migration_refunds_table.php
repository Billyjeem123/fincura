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
        if (!Schema::hasTable('migration_refunds')) {

            Schema::create('migration_refunds', function (Blueprint $table) {
                $table->id();

                $table->foreignId('user_id')
                    ->constrained()
                    ->cascadeOnDelete();

                $table->decimal('amount', 20, 2);

                $table->string('status')
                    ->default('completed'); // completed, failed, pending

                $table->string('nomba_ref')->nullable();
                $table->text('raw_response')->nullable();

                $table->timestamps();
            });

        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('migration_refunds');
    }
};
