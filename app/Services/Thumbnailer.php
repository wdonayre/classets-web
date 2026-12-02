<?php

namespace App\Services;

use App\Models\Blob;
use App\Models\Workspace;
use App\Storage\BlobStore;
use App\Storage\StorageManager;
use App\Support\FileKind;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Imagick;
use Throwable;
use ZipArchive;

/**
 * Makes previews once per stored object and keeps them on this server (browsing never reads
 * storage). Runs after the upload response, or later from `classets:previews`.
 *
 *   photo/image  ImageMagick (HEIC, AVIF, TIFF, PSD, camera RAW…) or GD    → thumb + viewer image + size
 *   pdf          pdftoppm first page, pdfinfo page count                   → thumb + viewer image + pages
 *   video        ffprobe length/size, ffmpeg frame ~1 s in (reads ranges) → thumb + poster + duration
 *   audio        ffprobe length, ffmpeg embedded cover art                → thumb (if cover) + duration
 *   office       the preview picture inside docx/xlsx/pptx/odt/pages/key   → thumb + viewer image (+ slides)
 *   svg/text/…   nothing to make: the viewer shows them, the grid shows an icon
 *
 * Every tool runs with a time limit; a failure only means "no preview", never a failed upload.
 */
class Thumbnailer
{
    public const THUMB = 480;

    public const LARGE = 1600;

    /** Largest original read in full for a preview, per kind (video/audio are read in ranges). */
    private const MAX_READ = ['image' => 120_000_000, 'photo' => 200_000_000, 'pdf' => 200_000_000, 'office' => 100_000_000];

    private string $tmp;

    public function make(Workspace $ws, Blob $blob, ?string $mime = null, ?string $name = null): void
    {
        if ($blob->preview_state !== null) {
            return;
        }
        $name ??= basename($blob->key());
        $kind = FileKind::of($mime, $name);
        $this->tmp = sys_get_temp_dir().'/classets-prev-'.bin2hex(random_bytes(6));
        @mkdir($this->tmp, 0700, true);
        $meta = [];
        $made = false;
        try {
            $store = StorageManager::for($ws);
            $made = match ($kind) {
                'image', 'photo' => $this->image($ws, $blob, $store, $kind, $name, $meta),
                'pdf' => $this->pdf($ws, $blob, $store, $meta),
                'video' => $this->video($ws, $blob, $store, $name, $meta),
                'audio' => $this->audio($ws, $blob, $store, $name, $meta),
                'office' => $this->office($ws, $blob, $store, $name, $meta),
                default => null,
            };
            $blob->update(['preview_state' => $made === null ? 'none' : ($made ? 'done' : 'failed'), 'preview_meta' => $meta ?: null]);
        } catch (Throwable $e) {
            Log::warning('Preview failed', ['blob' => $blob->id, 'kind' => $kind, 'error' => $e->getMessage()]);
            $blob->update(['preview_state' => 'failed', 'preview_meta' => $meta ?: null]);
        } finally {
            $this->cleanup();
        }
    }

    // -------------------------------------------------------------------------- kinds

    private function image(Workspace $ws, Blob $blob, BlobStore $store, string $kind, string $name, array &$meta): bool
    {
        $src = $this->download($store, $blob, $name, self::MAX_READ[$kind]);
        if (! $src) {
            return false;
        }
        // Photos browsers can't show get a viewer image; big web images too, so the viewer
        // doesn't have to pull a 20 MB original just to look at it.
        $large = $kind === 'photo' || $blob->size > 4_000_000;

        return $this->fromImageFile($ws, $blob, $src, $large, $meta);
    }

    private function pdf(Workspace $ws, Blob $blob, BlobStore $store, array &$meta): bool
    {
        $src = $this->download($store, $blob, 'doc.pdf', self::MAX_READ['pdf']);
        if (! $src) {
            return false;
        }
        $info = Process::timeout(30)->run(['pdfinfo', $src]);
        if ($info->successful() && preg_match('/^Pages:\s+(\d+)/m', $info->output(), $m)) {
            $meta['pages'] = (int) $m[1];
        }
        $out = $this->tmp.'/page';
        $r = Process::timeout(60)->run(['pdftoppm', '-jpeg', '-jpegopt', 'quality=85', '-f', '1', '-l', '1',
            '-scale-to', (string) self::LARGE, '-singlefile', $src, $out]);
        if (! $r->successful() || ! is_file($out.'.jpg')) {
            return false;
        }

        return $this->fromImageFile($ws, $blob, $out.'.jpg', true, $meta, keepSize: false);
    }

    private function video(Workspace $ws, Blob $blob, BlobStore $store, string $name, array &$meta): bool
    {
        $in = $this->avInput($store, $blob, $name);
        if (! $in) {
            return false;
        }
        $probe = $this->probe($in);
        if ($probe['duration'] ?? null) {
            $meta['duration'] = $probe['duration'];
        }
        if ($probe['width'] ?? null) {
            $meta['width'] = $probe['width'];
            $meta['height'] = $probe['height'];
        }
        $at = isset($meta['duration']) ? min(1.0, $meta['duration'] / 3) : 0;
        $frame = $this->tmp.'/frame.jpg';
        $r = Process::timeout(90)->run(['ffmpeg', '-nostdin', '-v', 'error', '-y', '-ss', sprintf('%.2f', $at), '-i', $in,
            '-frames:v', '1', '-vf', 'scale=\'min('.self::LARGE.',iw)\':-2', '-q:v', '3', $frame]);
        if (! $r->successful() || ! is_file($frame) || filesize($frame) === 0) {
            return false;
        }

        return $this->fromImageFile($ws, $blob, $frame, true, $meta, keepSize: false);
    }

    private function audio(Workspace $ws, Blob $blob, BlobStore $store, string $name, array &$meta): bool
    {
        $in = $this->avInput($store, $blob, $name);
        if (! $in) {
            return false;
        }
        $probe = $this->probe($in);
        if ($probe['duration'] ?? null) {
            $meta['duration'] = $probe['duration'];
        }
        if (! ($probe['cover'] ?? false)) {
            return ! empty($meta); // a length but no picture is still a useful result
        }
        $cover = $this->tmp.'/cover.jpg';
        $r = Process::timeout(60)->run(['ffmpeg', '-nostdin', '-v', 'error', '-y', '-i', $in, '-map', '0:v:0', '-frames:v', '1', $cover]);
        if (! $r->successful() || ! is_file($cover)) {
            return ! empty($meta);
        }

        return $this->fromImageFile($ws, $blob, $cover, false, $meta, keepSize: false);
    }

    private function office(Workspace $ws, Blob $blob, BlobStore $store, string $name, array &$meta): ?bool
    {
        $ext = FileKind::ext($name);
        if (in_array($ext, ['doc', 'xls', 'ppt', 'rtf'], true)) {
            return null; // old binary formats carry no usable preview
        }
        $src = $this->download($store, $blob, 'doc.zip', self::MAX_READ['office']);
        if (! $src) {
            return false;
        }
        $zip = new ZipArchive;
        if ($zip->open($src) !== true) {
            return null;
        }
        try {
            $slides = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                if (preg_match('#^ppt/slides/slide\d+\.xml$#', (string) $zip->getNameIndex($i))) {
                    $slides++;
                }
            }
            if ($slides) {
                $meta['slides'] = $slides;
            }
            foreach (['docProps/thumbnail.jpeg', 'docProps/thumbnail.jpg', 'docProps/thumbnail.png', 'Thumbnails/thumbnail.png',
                'QuickLook/Preview.jpg', 'QuickLook/Thumbnail.jpg', 'preview.jpg', 'preview-web.jpg', 'preview-micro.jpg'] as $entry) {
                $data = $zip->getFromName($entry);
                if ($data !== false && strlen($data) > 0) {
                    $file = $this->tmp.'/inner.'.pathinfo($entry, PATHINFO_EXTENSION);
                    file_put_contents($file, $data);

                    return $this->fromImageFile($ws, $blob, $file, true, $meta, keepSize: false);
                }
            }

            return empty($meta) ? null : true;
        } finally {
            $zip->close();
        }
    }

    // -------------------------------------------------------------------------- helpers

    /** Writes the 480 px thumb (and the 1600 px viewer image when $large) from a local image file. */
    private function fromImageFile(Workspace $ws, Blob $blob, string $file, bool $large, array &$meta, bool $keepSize = true): bool
    {
        $base = 'ws'.$ws->id.'/'.$blob->id.'.jpg'; // per blob: purging one copy must not remove another's
        $size = class_exists(Imagick::class)
            ? $this->resizeImagick($file, $base, $large)
            : $this->resizeGd($file, $base, $large);
        if (! $size) {
            return false;
        }
        if ($keepSize) { // the original's size; for a PDF page or video frame it's set elsewhere
            [$meta['width'], $meta['height']] = $size;
        }
        $blob->update(['thumb_path' => 'thumbs/'.$base, 'preview_path' => $large ? 'previews/'.$base : null]);

        return true;
    }

    /** @return array{int, int}|null original width and height */
    private function resizeImagick(string $file, string $base, bool $large): ?array
    {
        $im = new Imagick;
        $im->setResourceLimit(Imagick::RESOURCETYPE_MEMORY, 512 * 1024 * 1024);
        $im->setResourceLimit(Imagick::RESOURCETYPE_TIME, 60);
        $im->readImage($file.'[0]'); // first frame/page/layer only
        if (method_exists($im, 'autoOrient')) {
            $im->autoOrient();
        }
        $size = [$im->getImageWidth(), $im->getImageHeight()];
        $im->setImageBackgroundColor('white');
        $im = $im->mergeImageLayers(Imagick::LAYERMETHOD_FLATTEN);
        $im->setImageColorspace(Imagick::COLORSPACE_SRGB);
        $im->stripImage();
        $im->setImageFormat('jpeg');
        if ($large) {
            $big = clone $im;
            if (max($big->getImageWidth(), $big->getImageHeight()) > self::LARGE) {
                $big->thumbnailImage(self::LARGE, self::LARGE, true);
            }
            $big->setImageCompressionQuality(84);
            Storage::disk('local')->put('previews/'.$base, $big->getImagesBlob());
            $big->clear();
        }
        if (max($im->getImageWidth(), $im->getImageHeight()) > self::THUMB) {
            $im->thumbnailImage(self::THUMB, self::THUMB, true);
        }
        $im->setImageCompressionQuality(80);
        Storage::disk('local')->put('thumbs/'.$base, $im->getImagesBlob());
        $im->clear();

        return $size;
    }

    /** @return array{int, int}|null */
    private function resizeGd(string $file, string $base, bool $large): ?array
    {
        $img = @imagecreatefromstring((string) file_get_contents($file));
        if (! $img) {
            return null;
        }
        $w = imagesx($img);
        $h = imagesy($img);
        foreach (array_filter(['thumbs' => self::THUMB, 'previews' => $large ? self::LARGE : null]) as $dir => $max) {
            $scale = min(1, $max / max($w, $h));
            $tw = max(1, (int) round($w * $scale));
            $th = max(1, (int) round($h * $scale));
            $out = imagecreatetruecolor($tw, $th);
            imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
            imagecopyresampled($out, $img, 0, 0, 0, 0, $tw, $th, $w, $h);
            ob_start();
            imagejpeg($out, null, 80);
            Storage::disk('local')->put($dir.'/'.$base, (string) ob_get_clean());
        }

        return [$w, $h];
    }

    /** Copies the stored object to a temp file (keeping the extension, which ImageMagick needs). */
    private function download(BlobStore $store, Blob $blob, string $name, int $max): ?string
    {
        if ($blob->size > $max) {
            return null;
        }
        $stream = $store->read($blob->key());
        if (! $stream) {
            return null;
        }
        $ext = FileKind::ext($name) ?: 'bin';
        $path = $this->tmp.'/src.'.preg_replace('/[^a-z0-9]/', '', $ext);
        $out = fopen($path, 'wb');
        try {
            stream_copy_to_stream($stream, $out, $max + 1);
        } finally {
            fclose($out);
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return $path;
    }

    /** A URL ffmpeg can read in ranges (R2), or a temp copy for the local stand-in. */
    private function avInput(BlobStore $store, Blob $blob, string $name): ?string
    {
        return $store->fetchUrl($blob->key(), 600) ?? $this->download($store, $blob, $name, 4_000_000_000);
    }

    /** @return array{duration?: float, width?: int, height?: int, cover?: bool} */
    private function probe(string $in): array
    {
        $r = Process::timeout(60)->run(['ffprobe', '-v', 'error', '-show_entries',
            'format=duration:stream=codec_type,width,height:stream_disposition=attached_pic', '-of', 'json', $in]);
        if (! $r->successful()) {
            return [];
        }
        $j = json_decode($r->output(), true) ?: [];
        $out = [];
        if (is_numeric($j['format']['duration'] ?? null)) {
            $out['duration'] = round((float) $j['format']['duration'], 1);
        }
        foreach ($j['streams'] ?? [] as $s) {
            if (($s['codec_type'] ?? '') !== 'video') {
                continue;
            }
            if (! empty($s['disposition']['attached_pic'])) {
                $out['cover'] = true;
            } elseif (! isset($out['width']) && ! empty($s['width'])) {
                $out['width'] = (int) $s['width'];
                $out['height'] = (int) $s['height'];
            }
        }

        return $out;
    }

    private function cleanup(): void
    {
        if (! isset($this->tmp) || ! is_dir($this->tmp)) {
            return;
        }
        foreach (glob($this->tmp.'/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->tmp);
    }
}
