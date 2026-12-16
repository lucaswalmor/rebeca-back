<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('security_audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->string('event', 64);
            // Deliberately no FKs: deleting or deactivating a user must not rewrite history.
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->unsignedBigInteger('target_user_id')->nullable();
            $table->ipAddress('ip')->nullable();
            $table->string('user_agent', 32)->nullable();
            $table->json('context');
            $table->timestamp('created_at')->index();
            $table->index(['target_user_id', 'event', 'created_at']);
            $table->index(['actor_user_id', 'created_at']);
        });

        Schema::create('security_admin_login_ips', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id');
            $table->char('ip_hash', 64);
            $table->primary(['user_id', 'ip_hash']);
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropSoftDeletes();
        });

        Schema::dropIfExists('security_admin_login_ips');
        Schema::dropIfExists('security_audit_logs');
    }
};
