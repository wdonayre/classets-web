<?php

namespace Tests\Feature;

use App\Models\Blob;
use App\Models\FileEntry;
use App\Models\FileVersion;
use App\Models\Tag;
use App\Models\User;
use App\Models\Workspace;
use App\Services\FileSearch;
use App\Services\Workspaces;
use App\Services\Paths;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SearchTagsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $grace;

    private Workspace $ws;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = app(Workspaces::class)->register('William', 'william@example.com', 'correct-horse-battery');
        $this->ws = $this->owner->workspace();
        $this->grace = app(Workspaces::class)->register('Grace', 'grace@example.com', 'another-long-password');
        app(Workspaces::class)->invite($this->ws, $this->owner, 'grace@example.com', 'member');
        $this->grace->update(['current_workspace_id' => $this->ws->id]);
    }

    /** A stored file without going through upload (search only reads the records). */
    private function file(string $path, int $size, ?string $mime = null, ?string $modified = null): FileEntry
    {
        $folder = Paths::ensureFolder($this->ws, dirname($path));
        $blob = Blob::create(['workspace_id' => $this->ws->id, 'sha256' => hash('sha256', $path), 'size' => $size, 'key' => $path]);
        $file = FileEntry::create(['workspace_id' => $this->ws->id, 'folder_id' => $folder->id, 'name' => basename($path), 'path' => $path]);
        $v = FileVersion::create(['file_id' => $file->id, 'blob_id' => $blob->id, 'number' => 1, 'mime' => $mime,
            'modified_at' => $modified ?? now(), 'user_id' => $this->owner->id]);
        $file->update(['current_version_id' => $v->id]);

        return $file->fresh();
    }

    private function search(User $u, string $q, string $sort = 'best')
    {
        return $this->actingAs($u)->getJson('/search?q='.urlencode($q).'&sort='.$sort)->assertOk();
    }

    private function names($res): array
    {
        return collect($res->json('files'))->pluck('name')->all();
    }

    public function test_file_keeps_size_type_and_date_for_search(): void
    {
        $f = $this->file('Clients/Northwind/Invoice-114.pdf', 2_400_000, 'application/pdf', '2026-11-26 10:00:00');
        $this->assertSame(2_400_000, $f->size);
        $this->assertSame('pdf', $f->kind);
        $this->assertSame('2026-11-26', $f->modified_at->toDateString());
    }

    public function test_words_match_names_and_tags_and_filters_narrow(): void
    {
        $inv = $this->file('Clients/Northwind/Invoice-114.pdf', 2_400_000, 'application/pdf');
        $scan = $this->file('Orders/scan-0042.jpg', 4_800_000, 'image/jpeg');
        $this->file('Orders/tiny-invoice.txt', 900, 'text/plain');
        $this->file('Training/how-to.mp4', 86_000_000, 'video/mp4', now()->subYears(2)->toDateTimeString());
        $this->actingAs($this->owner)->postJson('/tags/apply', ['file_ids' => [$inv->id, $scan->id], 'name' => 'Orders'])->assertOk();
        $this->actingAs($this->owner)->postJson('/tags/apply', ['file_ids' => [$scan->id], 'name' => 'invoice'])->assertOk();

        // "invoice" matches two names and one tag; the name that starts with it comes first.
        $this->assertSame(['Invoice-114.pdf', 'tiny-invoice.txt', 'scan-0042.jpg'], $this->names($this->search($this->owner, 'invoice')));
        $this->assertSame(['Invoice-114.pdf', 'scan-0042.jpg'], $this->names($this->search($this->owner, 'invoice tag:orders size:>1mb')));
        $this->assertSame(['scan-0042.jpg'], $this->names($this->search($this->owner, 'type:image')));
        $this->assertSame(['Invoice-114.pdf'], $this->names($this->search($this->owner, 'in:"Clients/Northwind"')));
        $this->assertSame(['how-to.mp4'], $this->names($this->search($this->owner, 'modified:>1y')));
        $this->assertSame(['how-to.mp4', 'scan-0042.jpg', 'Invoice-114.pdf', 'tiny-invoice.txt'],
            $this->names($this->search($this->owner, 'size:>1b', 'size')));

        $res = $this->search($this->owner, 'invoice tag:orders size:>1mb');
        $this->assertSame(['tag', 'size'], collect($res->json('filters'))->pluck('key')->all());
        $this->assertSame('Bigger than 1MB', $res->json('filters.1.label'));
        $this->assertSame(['orders'], collect($res->json('files.0.tags'))->pluck('name')->all());
    }

    public function test_parser_reads_ranges_dates_and_quotes(): void
    {
        $p = app(FileSearch::class)->parse('beach day size:1mb..50mb modified:2026-11 in:"Clients/Alab Apparel" tag:"q4 plan" type:nope');
        $this->assertSame(['beach', 'day'], $p['words']);
        $this->assertSame([1_000_000, 50_000_000], [$p['size_min'], $p['size_max']]);
        $this->assertSame('Clients/Alab Apparel', $p['in']);
        $this->assertSame(['q4 plan'], $p['tags']);
        $this->assertSame([], $p['types']); // unknown type is ignored, not searched as text
        $this->assertStringStartsWith('2026-11-01', $p['since']);
        $this->assertStringStartsWith('2026-12-01', $p['before']);
    }

    public function test_search_only_covers_folders_the_person_can_see(): void
    {
        $this->file('Contracts/secret-invoice.pdf', 100, 'application/pdf');
        $this->file('Shared/team-invoice.pdf', 100, 'application/pdf');
        $this->assertSame([], $this->names($this->search($this->grace, 'invoice')));

        $shared = Paths::ensureFolder($this->ws, 'Shared');
        $this->actingAs($this->owner)->post('/access', ['folder_id' => $shared->id, 'user_id' => $this->grace->id, 'level' => 'view']);
        $this->assertSame(['team-invoice.pdf'], $this->names($this->search($this->grace, 'invoice')));
        $this->assertSame(2, $this->search($this->owner, 'invoice')->json('total'));
    }

    public function test_only_editors_change_tags_and_names_are_cleaned(): void
    {
        $f = $this->file('Shared/plan.pdf', 100, 'application/pdf');
        $shared = Paths::ensureFolder($this->ws, 'Shared');
        $this->actingAs($this->owner)->post('/access', ['folder_id' => $shared->id, 'user_id' => $this->grace->id, 'level' => 'view']);

        $this->actingAs($this->grace)->postJson('/tags/apply', ['file_ids' => [$f->id], 'name' => 'q4'])->assertStatus(422);
        $this->actingAs($this->owner)->postJson('/tags/apply', ['file_ids' => [$f->id], 'name' => '  Q4   Plan! '])
            ->assertOk()->assertJsonPath('tag.name', 'q4 plan')->assertJsonPath('changed', 1);
        $tag = Tag::firstOrFail();
        // View-only people see tags and can search by them, but can't remove them.
        $this->assertSame(['plan.pdf'], $this->names($this->search($this->grace, 'tag:"q4 plan"')));
        $this->actingAs($this->grace)->postJson('/tags/'.$tag->id.'/remove', ['file_ids' => [$f->id]])->assertStatus(422);
        $this->actingAs($this->owner)->postJson('/tags/'.$tag->id.'/remove', ['file_ids' => [$f->id]])->assertOk()->assertJsonPath('changed', 1);

        // Tags from another workspace can't be touched.
        $other = app(Workspaces::class)->register('Jo', 'jo@example.com', 'yet-another-password');
        $this->actingAs($other)->postJson('/tags/'.$tag->id.'/remove', ['file_ids' => [$f->id]])->assertNotFound();
        $this->actingAs($other)->postJson('/tags/apply', ['file_ids' => [$f->id], 'name' => 'x'])->assertOk()->assertJsonPath('changed', 0);
    }

    public function test_tag_list_rename_merge_recolour_delete(): void
    {
        $a = $this->file('Shared/a.pdf', 1, 'application/pdf');
        $b = $this->file('Shared/b.pdf', 1, 'application/pdf');
        $this->actingAs($this->owner)->postJson('/tags/apply', ['file_ids' => [$a->id], 'name' => 'invoices']);
        $this->actingAs($this->owner)->postJson('/tags/apply', ['file_ids' => [$a->id, $b->id], 'name' => 'invoice']);
        $plural = Tag::where('name', 'invoices')->firstOrFail();
        $single = Tag::where('name', 'invoice')->firstOrFail();

        $this->actingAs($this->owner)->get('/tags?q=inv')->assertOk()->assertJsonPath('0.name', 'invoice')->assertJsonPath('0.count', 2);
        $this->actingAs($this->owner)->get('/settings')->assertInertia(fn (Assert $p) => $p->has('tags', 2));
        $this->actingAs($this->grace)->get('/settings')->assertInertia(fn (Assert $p) => $p->where('tags', null));

        // Members can't change the list.
        $this->actingAs($this->grace)->post('/settings/tags/'.$plural->id, ['name' => 'x'])->assertSessionHas('error');
        // Renaming onto an existing name merges.
        $this->actingAs($this->owner)->post('/settings/tags/'.$plural->id, ['name' => 'Invoice'])->assertSessionHas('success');
        $this->assertNull(Tag::find($plural->id));
        $this->assertSame(2, $single->files()->count());
        $this->actingAs($this->owner)->post('/settings/tags/'.$single->id, ['color' => 5]);
        $this->assertSame(5, $single->fresh()->color);
        $this->actingAs($this->owner)->post('/settings/tags/'.$single->id.'/delete')->assertSessionHas('success');
        $this->assertSame(0, Tag::count());
        $this->assertSame(2, FileEntry::count()); // files stay
    }

    public function test_tags_show_on_the_folder_page_and_details(): void
    {
        $f = $this->file('Shared/a.pdf', 1, 'application/pdf');
        $this->actingAs($this->owner)->postJson('/tags/apply', ['file_ids' => [$f->id], 'name' => 'orders']);
        $this->withoutVite();
        $this->actingAs($this->owner)->get('/files/Shared')->assertInertia(fn (Assert $p) => $p->where('files.0.tags.0.name', 'orders'));
        $this->actingAs($this->owner)->getJson('/file/'.$f->id)->assertJsonPath('tags.0.name', 'orders');
    }
}
