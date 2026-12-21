<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('safehaven_identity_verifications')) {
            Schema::create('safehaven_identity_verifications', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->onDelete('cascade');
                $table->string('identity_id', 120)->unique();
                $table->string('identity_type', 32)->nullable();
                $table->string('identity_number_hash', 64)->nullable()->index();
                $table->string('external_reference', 120)->nullable();
                $table->string('email_address')->nullable();
                $table->string('phone_number', 32)->nullable();
                $table->string('status', 32)->default('initiated');
                $table->boolean('otp_verified')->default(false);
                $table->timestamp('account_provisioned_at')->nullable();
                $table->timestamp('account_email_sent_at')->nullable();
                $table->text('last_error')->nullable();
                $table->timestamps();

                $table->index(['user_id', 'status'], 'idx_sh_iv_user_status');
            });
        }

        if (Schema::hasTable('virtual_accounts') && !Schema::hasColumn('virtual_accounts', 'account_ready_email_sent_at')) {
            Schema::table('virtual_accounts', function (Blueprint $table) {
                $table->timestamp('account_ready_email_sent_at')->nullable()->after('upgraded_at');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('virtual_accounts') && Schema::hasColumn('virtual_accounts', 'account_ready_email_sent_at')) {
            Schema::table('virtual_accounts', function (Blueprint $table) {
                $table->dropColumn('account_ready_email_sent_at');
            });
        }

        Schema::dropIfExists('safehaven_identity_verifications');
    }
};
