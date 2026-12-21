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
        if (config('app.name') !== 'BillVault') {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('has_received_migration_transfer')
                ->default(false)
                ->after('email');
        });
    }

    public function down(): void
    {
        if (config('app.name') !== 'Billvault') {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('has_received_migration_transfer');
        });
    }

};
