<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        // Get database name
        $databaseName = DB::getDatabaseName();

        // Get all tables that are NOT currently InnoDB
        $tables = DB::select("
            SELECT TABLE_NAME
            FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = ?
            AND ENGINE != 'InnoDB'
            AND TABLE_TYPE = 'BASE TABLE'
        ", [$databaseName]);

        // Disable foreign key checks during alteration
        Schema::disableForeignKeyConstraints();

        foreach ($tables as $table) {
            $tableName = $table->TABLE_NAME;
            DB::statement("ALTER TABLE `{$tableName}` ENGINE = InnoDB;");
        }

        Schema::enableForeignKeyConstraints();
    }

    public function down(): void
    {
    }
};
