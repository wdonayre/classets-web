<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Built-in storage (platform bucket, one folder per workspace, size limit) and readable object
 * keys. Each blob now has its own key, so two files with the same bytes are two objects.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspaces', function (Blueprint $t) {
            $t->string('storage_folder', 80)->nullable()->unique(); // built-in only: "<id>-<slug>", set once
            $t->unsignedBigInteger('bytes_used')->default(0);       // all stored versions, incl. trash
            $t->unsignedBigInteger('storage_limit')->nullable();    // custom built-in limit; null = platform default
        });

        Schema::table('blobs', function (Blueprint $t) {
            $t->string('key', 1024)->nullable(); // null = old content-addressed key f/<xx>/<sha256>
            $t->index(['workspace_id', 'sha256']); // added first: MySQL's foreign key needs an index on workspace_id
        });
        Schema::table('blobs', function (Blueprint $t) {
            $t->dropUnique(['workspace_id', 'sha256']);
        });

        foreach (DB::table('blobs')->selectRaw('workspace_id, SUM(size) AS s')->groupBy('workspace_id')->get() as $row) {
            DB::table('workspaces')->where('id', $row->workspace_id)->update(['bytes_used' => (int) $row->s]);
        }
    }

    public function down(): void
    {
        Schema::table('blobs', function (Blueprint $t) {
            $t->unique(['workspace_id', 'sha256']);
        });
        Schema::table('blobs', function (Blueprint $t) {
            $t->dropIndex(['workspace_id', 'sha256']);
            $t->dropColumn('key');
        });
        Schema::table('workspaces', function (Blueprint $t) {
            $t->dropUnique(['storage_folder']);
            $t->dropColumn(['storage_folder', 'bytes_used', 'storage_limit']);
        });
    }
};
