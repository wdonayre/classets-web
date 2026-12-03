<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Direct sync (app docs/direct-sync.md).
 *   blobs.stored    false = the server never got the bytes ("Direct only" folders); they live on
 *                   devices only, cost no storage and have no preview
 *   devices.direct  last hello: {port, addresses[], public_ip, at}
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('blobs', function (Blueprint $t) {
            $t->boolean('stored')->default(true)->after('size');
        });
        Schema::table('devices', function (Blueprint $t) {
            $t->json('direct')->nullable()->after('stats');
        });
    }

    public function down(): void
    {
        Schema::table('blobs', fn (Blueprint $t) => $t->dropColumn('stored'));
        Schema::table('devices', fn (Blueprint $t) => $t->dropColumn('direct'));
    }
};
