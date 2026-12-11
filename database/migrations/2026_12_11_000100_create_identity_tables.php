<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->uuid('public_id')->nullable()->unique()->after('id');
            $t->string('phone', 20)->nullable()->after('email');
            $t->string('status', 20)->default('active')->index()->after('password');
            $t->text('totp_secret')->nullable();
            $t->timestamp('totp_confirmed_at')->nullable();
            $t->text('recovery_codes')->nullable();
            $t->unsignedSmallInteger('failed_logins')->default(0);
            $t->timestamp('locked_until')->nullable();
            $t->timestamp('last_login_at')->nullable();
            $t->unsignedInteger('session_version')->default(1);
        });

        Schema::create('permissions', function (Blueprint $t) {
            $t->id();
            $t->string('key', 80)->unique();
            $t->string('scope', 20)->index();
            $t->string('module', 40);
            $t->string('label');
        });

        Schema::create('roles', function (Blueprint $t) {
            $t->id();
            $t->string('scope', 20);
            $t->unsignedBigInteger('scope_id')->nullable();
            $t->string('key', 60);
            $t->string('name');
            $t->unsignedSmallInteger('rank')->default(10);
            $t->boolean('is_system')->default(false);
            $t->timestamps();
            $t->unique(['scope', 'scope_id', 'key']);
        });

        Schema::create('permission_role', function (Blueprint $t) {
            $t->foreignId('role_id')->constrained()->cascadeOnDelete();
            $t->foreignId('permission_id')->constrained()->cascadeOnDelete();
            $t->primary(['role_id', 'permission_id']);
        });

        Schema::create('memberships', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->string('scope', 20);
            $t->unsignedBigInteger('scope_id')->nullable();
            $t->foreignId('role_id')->constrained()->restrictOnDelete();
            $t->string('status', 20)->default('active');
            $t->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('revoked_at')->nullable();
            $t->timestamps();
            $t->index(['scope', 'scope_id', 'status']);
            $t->unique(['user_id', 'scope', 'scope_id']);
        });

        Schema::create('invitations', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->string('email');
            $t->string('name')->nullable();
            $t->string('scope', 20);
            $t->unsignedBigInteger('scope_id')->nullable();
            $t->foreignId('role_id')->constrained()->restrictOnDelete();
            $t->string('token_hash', 64)->unique();
            $t->timestamp('expires_at');
            $t->timestamp('accepted_at')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['email', 'scope', 'scope_id']);
        });

        Schema::create('notifications_inbox', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('type', 60);
            $t->string('title');
            $t->text('body')->nullable();
            $t->string('link')->nullable();
            $t->string('dedupe_key')->nullable()->unique();
            $t->timestamp('read_at')->nullable();
            $t->timestamps();
            $t->index(['user_id', 'read_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications_inbox');
        Schema::dropIfExists('invitations');
        Schema::dropIfExists('memberships');
        Schema::dropIfExists('permission_role');
        Schema::dropIfExists('roles');
        Schema::dropIfExists('permissions');
    }
};
