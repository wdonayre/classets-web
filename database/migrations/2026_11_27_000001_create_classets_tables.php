<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workspaces', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('kind')->default('personal'); // personal | organization
            $t->foreignId('owner_id')->constrained('users');
            $t->string('storage_driver')->default('local'); // local | r2
            $t->text('storage_config')->nullable(); // encrypted JSON (R2 account, bucket, keys)
            $t->string('clauth_org')->nullable();
            $t->string('clauth_domain')->nullable();
            $t->boolean('require_clauth')->default(false);
            $t->json('settings')->nullable();
            $t->timestamps();
        });

        Schema::table('users', function (Blueprint $t) {
            $t->foreignId('current_workspace_id')->nullable()->after('remember_token');
        });

        Schema::create('memberships', function (Blueprint $t) {
            $t->id();
            $t->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('role')->default('member'); // owner | admin | member
            $t->string('source')->default('local'); // local | clauth
            $t->timestamps();
            $t->unique(['workspace_id', 'user_id']);
        });

        Schema::create('invites', function (Blueprint $t) {
            $t->id();
            $t->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $t->string('email');
            $t->string('role')->default('member');
            $t->foreignId('invited_by')->constrained('users');
            $t->timestamp('accepted_at')->nullable();
            $t->timestamps();
            $t->unique(['workspace_id', 'email']);
        });

        Schema::create('folders', function (Blueprint $t) {
            $t->id();
            $t->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $t->foreignId('parent_id')->nullable()->constrained('folders')->cascadeOnDelete();
            $t->string('name');
            $t->string('path', 1024);
            // sha256(path), set by the model: a unique index on the path itself is too long for MySQL.
            $t->char('path_hash', 64);
            $t->string('travel')->nullable(); // null = inherit; cloud_direct | direct_only | web_only | hidden
            $t->timestamps();
            $t->unique(['workspace_id', 'path_hash']);
        });

        Schema::create('folder_access', function (Blueprint $t) {
            $t->id();
            $t->foreignId('folder_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('level'); // edit | view | none
            $t->timestamps();
            $t->unique(['folder_id', 'user_id']);
        });

        Schema::create('blobs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $t->string('sha256', 64);
            $t->unsignedBigInteger('size');
            $t->string('thumb_path')->nullable();
            $t->timestamps();
            $t->unique(['workspace_id', 'sha256']);
        });

        Schema::create('devices', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('name');
            $t->string('os');
            $t->string('kind')->default('desktop'); // desktop | mobile
            $t->string('app_version')->nullable();
            $t->string('public_key');
            $t->string('token_hash', 64)->unique();
            $t->string('status')->default('active'); // active | revoked
            $t->boolean('wipe_on_revoke')->default(true);
            $t->foreignId('approved_by')->nullable()->constrained('users');
            $t->timestamp('last_seen_at')->nullable();
            $t->string('last_ip')->nullable();
            $t->json('stats')->nullable();
            $t->timestamps();
        });

        Schema::create('files', function (Blueprint $t) {
            $t->id();
            $t->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $t->foreignId('folder_id')->constrained()->cascadeOnDelete();
            $t->string('name');
            $t->string('path', 1024);
            $t->char('path_hash', 64); // sha256(path), set by the model
            $t->unsignedBigInteger('current_version_id')->nullable();
            $t->timestamp('trashed_at')->nullable();
            $t->timestamps();
            $t->unique(['workspace_id', 'path_hash']);
        });

        Schema::create('file_versions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('file_id')->constrained()->cascadeOnDelete();
            $t->foreignId('blob_id')->constrained();
            $t->unsignedInteger('number');
            $t->string('mime')->nullable();
            $t->timestamp('modified_at')->nullable();
            $t->foreignId('user_id')->nullable()->constrained();
            $t->uuid('device_id')->nullable();
            $t->timestamps();
        });

        Schema::create('uploads', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained();
            $t->uuid('device_id')->nullable();
            $t->string('path', 1024);
            $t->string('sha256', 64);
            $t->unsignedBigInteger('size');
            $t->string('mime')->nullable();
            $t->timestamp('modified_at')->nullable();
            $t->timestamp('expires_at');
            $t->timestamp('completed_at')->nullable();
            $t->timestamps();
        });

        Schema::create('changes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $t->foreignId('file_id')->constrained()->cascadeOnDelete();
            $t->string('path', 1024);
            $t->boolean('deleted')->default(false);
            $t->unsignedBigInteger('version_id');
            $t->timestamp('created_at')->nullable();
            $t->index(['workspace_id', 'id']);
        });

        Schema::create('pairings', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('user_code', 9)->unique();
            $t->string('name');
            $t->string('os');
            $t->string('kind')->default('desktop');
            $t->string('app_version')->nullable();
            $t->string('public_key');
            $t->string('status')->default('pending'); // pending | requested | approved | denied | claimed
            $t->foreignId('workspace_id')->nullable()->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained(); // the person the device will belong to
            $t->uuid('device_id')->nullable();
            $t->text('token_plain')->nullable(); // encrypted; cleared once claimed
            $t->string('ip')->nullable();
            $t->timestamp('expires_at');
            $t->timestamps();
        });

        Schema::create('device_folder_rules', function (Blueprint $t) {
            $t->id();
            $t->uuid('device_id');
            $t->foreignId('folder_id')->constrained()->cascadeOnDelete();
            $t->string('mode'); // sync | on_demand | off
            $t->boolean('locked')->default(false);
            $t->timestamps();
            $t->unique(['device_id', 'folder_id']);
        });

        Schema::create('activities', function (Blueprint $t) {
            $t->id();
            $t->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->uuid('device_id')->nullable();
            $t->string('action');
            $t->string('subject', 1024)->nullable();
            $t->json('meta')->nullable();
            $t->string('ip')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->index(['workspace_id', 'id']);
        });
    }

    public function down(): void
    {
        foreach (['activities', 'device_folder_rules', 'pairings', 'changes', 'uploads', 'file_versions', 'files',
            'devices', 'blobs', 'folder_access', 'folders', 'invites', 'memberships'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('current_workspace_id'));
        Schema::dropIfExists('workspaces');
    }
};
