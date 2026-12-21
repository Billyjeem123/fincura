<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::table('user_devices', function (Blueprint $table) {
            $table->boolean('is_new_device')->default(false)->after('is_active');
            $table->timestamp('verified_at')->nullable()->after('is_new_device');
            $table->timestamp('restriction_lifted_at')->nullable()->after('verified_at');
        });
    }

    public function down()
    {
        Schema::table('user_devices', function (Blueprint $table) {
            $table->dropColumn(['is_new_device', 'verified_at', 'restriction_lifted_at']);
        });
    }
};
