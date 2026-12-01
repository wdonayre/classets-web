<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Superadmin + platform settings + bandwidth records.
 * Personal workspaces become built-in only: those with no stored files are switched now.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->boolean('is_superadmin')->default(false);
            $t->timestamp('last_sign_in_at')->nullable();
        });

        // Values are encrypted with the app key (see App\Services\PlatformSettings).
        Schema::create('platform_settings', function (Blueprint $t) {
            $t->string('key', 80)->primary();
            $t->text('value')->nullable();
            $t->timestamps();
        });

        // Bytes moved through Classets links, one row per day × workspace × person × device.
        // user_id 0 / device_id '' = not known (e.g. a web download).
        Schema::create('transfer_days', function (Blueprint $t) {
            $t->id();
            $t->date('day');
            $t->unsignedBigInteger('workspace_id');
            $t->unsignedBigInteger('user_id')->default(0);
            $t->string('device_id', 36)->default('');
            $t->unsignedBigInteger('bytes_up')->default(0);
            $t->unsignedBigInteger('bytes_down')->default(0);
            $t->unsignedInteger('uploads')->default(0);
            $t->unsignedInteger('downloads')->default(0);
            $t->unique(['day', 'workspace_id', 'user_id', 'device_id']);
            $t->index(['user_id', 'day']);
            $t->index(['workspace_id', 'day']);
        });

        // What superadmins did (who, what, when, from where). Never key values.
        Schema::create('admin_log', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('action', 80);
            $t->string('target')->nullable();
            $t->json('meta')->nullable();
            $t->string('ip', 64)->nullable();
            $t->timestamp('created_at')->nullable();
        });

        DB::table('workspaces')->where('kind', 'personal')->where('storage_driver', '!=', 'builtin')
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('blobs')->whereColumn('blobs.workspace_id', 'workspaces.id'))
            ->update(['storage_driver' => 'builtin']);
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_log');
        Schema::dropIfExists('transfer_days');
        Schema::dropIfExists('platform_settings');
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['is_superadmin', 'last_sign_in_at']));
    }
};
