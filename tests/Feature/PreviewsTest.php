<?php

namespace Tests\Feature;

use App\Models\Blob;
use App\Models\FileEntry;
use App\Models\User;
use App\Services\Thumbnailer;
use App\Services\Workspaces;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Imagick;
use Tests\TestCase;
use ZipArchive;

/**
 * Real sample files through the preview maker (needs ImageMagick or GD, pdftoppm, ffmpeg on the
 * machine running the tests; a test is skipped when its tool is missing).
 */
class PreviewsTest extends TestCase
{
    use RefreshDatabase;

    private User $u;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['classets.local_storage' => true]);
        $this->u = app(Workspaces::class)->register('Ana Test', 'ana@example.test', 'correct-horse-battery');
        $this->dir = sys_get_temp_dir().'/classets-test-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*') ?: []);
        @rmdir($this->dir);
        parent::tearDown();
    }

    /** Upload through the same path as the browser, then run the preview maker. */
    private function upload(string $name, string $bytes, ?string $mime = null): FileEntry
    {
        $intent = $this->actingAs($this->u)->postJson('/web-upload/intent', [
            'path' => 'My files/'.$name, 'sha256' => hash('sha256', $bytes), 'size' => strlen($bytes), 'mime' => $mime,
        ])->assertOk()->json();
        $put = parse_url($intent['url']);
        $this->call('PUT', $put['path'].'?'.$put['query'], [], [], [], ['CONTENT_TYPE' => 'application/octet-stream'], $bytes)->assertOk();
        $this->actingAs($this->u)->postJson('/web-upload/commit', ['upload_id' => $intent['upload_id']])->assertOk();
        $file = FileEntry::where('path', 'My files/'.$name)->firstOrFail();
        $blob = $file->current->blob;
        if ($blob->preview_state === null) { // the after-response run doesn't happen inside tests
            app(Thumbnailer::class)->make($this->u->workspace(), $blob, $file->current->mime, $file->name);
        }

        return $file->fresh();
    }

    private function blob(FileEntry $f): Blob
    {
        return $f->current->blob->fresh();
    }

    private function needs(string $tool): void
    {
        if (! Process::run(['which', $tool])->successful()) {
            $this->markTestSkipped("$tool is not installed here");
        }
    }

    private function jpeg(int $w, int $h): string
    {
        $img = imagecreatetruecolor($w, $h);
        imagefilledrectangle($img, 0, 0, $w, $h, imagecolorallocate($img, 30, 120, 200));
        ob_start();
        imagejpeg($img, null, 90);

        return (string) ob_get_clean();
    }

    public function test_photo_gets_a_thumb_and_its_size(): void
    {
        $file = $this->upload('beach.jpg', $this->jpeg(2000, 1000), 'image/jpeg');
        $b = $this->blob($file);
        $this->assertSame('done', $b->preview_state);
        $this->assertSame(['width' => 2000, 'height' => 1000], $b->preview_meta);
        Storage::disk('local')->assertExists($b->thumb_path);
        $this->assertNull($b->preview_path); // small web image: the viewer shows the original
        [$tw] = getimagesizefromstring(Storage::disk('local')->get($b->thumb_path));
        $this->assertSame(480, $tw);

        $this->actingAs($this->u)->getJson('/file/'.$file->id)->assertOk()
            ->assertJsonPath('kind', 'image')->assertJsonPath('inline', true)->assertJsonPath('meta.width', 2000);
    }

    public function test_formats_browsers_cant_show_get_a_viewer_image(): void
    {
        if (! class_exists(Imagick::class) || ! in_array('TIFF', Imagick::queryFormats(), true)) {
            $this->markTestSkipped('ImageMagick with TIFF is not available');
        }
        $im = new Imagick;
        $im->newImage(3000, 2000, 'orange');
        $im->setImageFormat('tiff');
        $file = $this->upload('scan.tiff', $im->getImageBlob(), 'image/tiff');
        $b = $this->blob($file);
        $this->assertSame('done', $b->preview_state);
        $this->assertSame(3000, $b->preview_meta['width']);
        Storage::disk('local')->assertExists($b->preview_path);
        [$pw, $ph] = getimagesizefromstring(Storage::disk('local')->get($b->preview_path));
        $this->assertSame([1600, 1067], [$pw, $ph]);
        $this->actingAs($this->u)->getJson('/file/'.$file->id)->assertJsonPath('kind', 'photo')->assertJsonPath('inline', false);
    }

    public function test_pdf_gets_its_first_page_and_page_count(): void
    {
        $this->needs('pdftoppm');
        $file = $this->upload('invoice.pdf', $this->pdf(3), 'application/pdf');
        $b = $this->blob($file);
        $this->assertSame('done', $b->preview_state);
        $this->assertSame(3, $b->preview_meta['pages']);
        Storage::disk('local')->assertExists($b->thumb_path);
        Storage::disk('local')->assertExists($b->preview_path);
    }

    public function test_video_gets_a_poster_frame_and_length(): void
    {
        $this->needs('ffmpeg');
        $out = $this->dir.'/clip.mp4';
        Process::run(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'testsrc=duration=3:size=320x240:rate=10', '-pix_fmt', 'yuv420p', $out])->throw();
        $file = $this->upload('clip.mp4', file_get_contents($out), 'video/mp4');
        $b = $this->blob($file);
        $this->assertSame('done', $b->preview_state);
        $this->assertEqualsWithDelta(3.0, $b->preview_meta['duration'], 0.2);
        $this->assertSame(320, $b->preview_meta['width']);
        Storage::disk('local')->assertExists($b->preview_path);
        $this->actingAs($this->u)->getJson('/file/'.$file->id)->assertJsonPath('kind', 'video')->assertJsonPath('playable', true);
    }

    public function test_audio_gets_its_length(): void
    {
        $this->needs('ffmpeg');
        $out = $this->dir.'/tone.m4a';
        Process::run(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'sine=duration=2', $out])->throw();
        $b = $this->blob($this->upload('tone.m4a', file_get_contents($out), 'audio/mp4'));
        $this->assertSame('done', $b->preview_state);
        $this->assertEqualsWithDelta(2.0, $b->preview_meta['duration'], 0.2);
        $this->assertNull($b->thumb_path); // no cover art in this one
    }

    public function test_office_file_uses_the_picture_inside_it_and_counts_slides(): void
    {
        $zipPath = $this->dir.'/deck.pptx';
        $zip = new ZipArchive;
        $zip->open($zipPath, ZipArchive::CREATE);
        foreach ([1, 2, 3] as $n) {
            $zip->addFromString("ppt/slides/slide{$n}.xml", '<p:sld/>');
        }
        $zip->addFromString('docProps/thumbnail.jpeg', $this->jpeg(256, 144));
        $zip->close();
        $b = $this->blob($this->upload('deck.pptx', file_get_contents($zipPath)));
        $this->assertSame('done', $b->preview_state);
        $this->assertSame(3, $b->preview_meta['slides']);
        Storage::disk('local')->assertExists($b->thumb_path);
    }

    public function test_text_and_archives_need_no_preview(): void
    {
        $this->assertSame('none', $this->blob($this->upload('notes.md', "# Kickoff\n- dates\n", 'text/markdown'))->preview_state);
        $this->assertSame('none', $this->blob($this->upload('stuff.zip', 'PK not really'))->preview_state);
    }

    public function test_viewer_opens_inline_only_what_is_safe(): void
    {
        $photo = $this->upload('beach.jpg', $this->jpeg(100, 100), 'image/jpeg');
        $link = $this->actingAs($this->u)->get('/file/'.$photo->id.'/view')->assertRedirect()->headers->get('Location');
        $this->assertStringContainsString('i=1', $link);
        $res = $this->get(substr($link, strlen(config('app.url'))));
        $res->assertOk();
        $this->assertSame('image/jpeg', $res->headers->get('Content-Type'));
        $this->assertStringStartsWith('sandbox', (string) $res->headers->get('Content-Security-Policy'));

        // An HTML file is shown as plain text, never run as a page.
        $page = $this->upload('page.html', '<script>alert(1)</script>', 'text/html');
        $link = $this->actingAs($this->u)->get('/file/'.$page->id.'/view')->headers->get('Location');
        $this->assertStringContainsString(rawurlencode('text/plain; charset=utf-8'), $link);

        // A zip is downloaded, not opened.
        $zip = $this->upload('stuff.zip', 'PK not really');
        $link = $this->actingAs($this->u)->get('/file/'.$zip->id.'/view')->headers->get('Location');
        $this->assertStringNotContainsString('i=1', $link);

        // Someone without access can't open it.
        $other = app(Workspaces::class)->register('Jo Test', 'jo@example.test', 'correct-horse-battery');
        $this->actingAs($other)->get('/file/'.$photo->id.'/view')->assertNotFound();
    }

    public function test_previews_command_fills_in_older_files(): void
    {
        $file = $this->upload('beach.jpg', $this->jpeg(800, 600), 'image/jpeg');
        $this->blob($file)->update(['preview_state' => null, 'thumb_path' => null]);
        $this->artisan('classets:previews')->expectsOutputToContain('1 made')->assertSuccessful();
        $this->assertSame('done', $this->blob($file)->preview_state);
    }

    /** A small valid PDF with $n empty pages (offsets computed so pdfinfo/pdftoppm accept it). */
    private function pdf(int $n): string
    {
        $objs = ['<< /Type /Catalog /Pages 2 0 R >>'];
        $kids = implode(' ', array_map(fn ($i) => (3 + $i).' 0 R', range(0, $n - 1)));
        $objs[] = "<< /Type /Pages /Kids [$kids] /Count $n >>";
        for ($i = 0; $i < $n; $i++) {
            $objs[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] >>';
        }
        $out = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objs as $i => $o) {
            $offsets[] = strlen($out);
            $out .= ($i + 1)." 0 obj\n$o\nendobj\n";
        }
        $xref = strlen($out);
        $out .= 'xref'."\n0 ".(count($objs) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $off) {
            $out .= sprintf("%010d 00000 n \n", $off);
        }

        return $out.'trailer'."\n<< /Size ".(count($objs) + 1)." /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
    }
}
