<?php

use App\Support\FileKind;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Tags + search (plan SPEC-storage-admin-search.md §3).
 *   files.size/mime/kind/modified_at  copied from the current version whenever it changes (FileEntry
 *                                     model), so search needs no joins and never touches storage
 *   tags                              per workspace, lowercase names, colour 1–6
 *   file_tag                          which files carry which tags
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('files', function (Blueprint $t) {
            $t->unsignedBigInteger('size')->nullable()->after('current_version_id');
            $t->string('mime', 120)->nullable()->after('size');
            $t->string('kind', 12)->nullable()->after('mime');
            $t->timestamp('modified_at')->nullable()->after('kind');
            $t->index(['workspace_id', 'name']);
            $t->index(['workspace_id', 'size']);
            $t->index(['workspace_id', 'kind']);
            $t->index(['workspace_id', 'modified_at']);
        });

        Schema::create('tags', function (Blueprint $t) {
            $t->id();
            $t->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $t->string('name', 40);
            $t->unsignedTinyInteger('color')->default(1);
            $t->timestamps();
            $t->unique(['workspace_id', 'name']);
        });

        Schema::create('file_tag', function (Blueprint $t) {
            $t->foreignId('file_id')->constrained('files')->cascadeOnDelete();
            $t->foreignId('tag_id')->constrained()->cascadeOnDelete();
            $t->primary(['file_id', 'tag_id']);
            $t->index('tag_id');
        });

        // Backfill from each file's current version.
        DB::table('files')->whereNotNull('current_version_id')->orderBy('id')->chunkById(500, function ($files) {
            $versions = DB::table('file_versions')->join('blobs', 'blobs.id', '=', 'file_versions.blob_id')
                ->whereIn('file_versions.id', $files->pluck('current_version_id'))
                ->get(['file_versions.id', 'file_versions.mime', 'file_versions.modified_at', 'blobs.size'])->keyBy('id');
            foreach ($files as $f) {
                $v = $versions[$f->current_version_id] ?? null;
                if ($v) {
                    DB::table('files')->where('id', $f->id)->update([
                        'size' => $v->size, 'mime' => $v->mime, 'kind' => FileKind::of($v->mime, $f->name), 'modified_at' => $v->modified_at,
                    ]);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('file_tag');
        Schema::dropIfExists('tags');
        Schema::table('files', function (Blueprint $t) {
            $t->dropIndex(['workspace_id', 'name']);
            $t->dropIndex(['workspace_id', 'size']);
            $t->dropIndex(['workspace_id', 'kind']);
            $t->dropIndex(['workspace_id', 'modified_at']);
            $t->dropColumn(['size', 'mime', 'kind', 'modified_at']);
        });
    }
};
