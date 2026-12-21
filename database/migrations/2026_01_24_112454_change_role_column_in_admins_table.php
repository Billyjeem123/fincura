<?php


use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Modify the admins table
        Schema::table('admins', function (Blueprint $table) {
            // Change 'role' column from ENUM to STRING
            $table->string('role')->change();
        });

        // Modify the roles table with raw SQL (MySQL only)
        if (DB::getDriverName() === 'mysql') {
            DB::statement("
                ALTER TABLE roles
                MODIFY id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                MODIFY name VARCHAR(255) NOT NULL,
                MODIFY guard_name VARCHAR(255) NOT NULL DEFAULT 'admin',
                MODIFY created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                MODIFY updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP;
            ");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Revert the admins table role column back to ENUM
        Schema::table('admins', function (Blueprint $table) {
            $table->enum('role', ['super-admin', 'admin', 'manager'])->change();
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement("
                ALTER TABLE roles
                MODIFY id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                MODIFY name VARCHAR(191) NOT NULL,
                MODIFY guard_name VARCHAR(191) NOT NULL,
                MODIFY created_at TIMESTAMP NULL,
                MODIFY updated_at TIMESTAMP NULL
            ");
        }
    }
};
