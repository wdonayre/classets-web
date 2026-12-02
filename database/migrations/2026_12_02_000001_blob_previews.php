<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Previews for every kind of file (made on this server, once per stored object):
 *   thumb_path    480 px JPEG for the file grid (existed before, images only)
 *   preview_path  1600 px JPEG for the viewer, when the browser can't show the original
 *                 (HEIC, RAW, TIFF, PSD…) or for PDF first pages and video poster frames
 *   preview_meta  small facts: width, height, duration, pages, slides
 *   preview_state null = not tried yet · done · none (nothing to make) · failed
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('blobs', function (Blueprint $t) {
            $t->string('preview_path')->nullable()->after('thumb_path');
            $t->json('preview_meta')->nullable()->after('preview_path');
            $t->string('preview_state', 16)->nullable()->after('preview_meta');
            $t->index('preview_state');
        });
    }

    public function down(): void
    {
        Schema::table('blobs', function (Blueprint $t) {
            $t->dropIndex(['preview_state']);
            $t->dropColumn(['preview_path', 'preview_meta', 'preview_state']);
        });
    }
};
