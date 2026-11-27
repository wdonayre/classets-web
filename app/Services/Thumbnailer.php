<?php

namespace App\Services;

use App\Models\Blob;
use App\Models\Workspace;
use App\Storage\StorageManager;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/** Makes a small JPEG preview once per stored image and keeps it on this server. */
class Thumbnailer
{
    public const MAX_SOURCE_BYTES = 40 * 1024 * 1024;

    public function make(Workspace $ws, Blob $blob): void
    {
        if ($blob->thumb_path || $blob->size > self::MAX_SOURCE_BYTES) {
            return;
        }
        $stream = StorageManager::for($ws)->read($blob->key());
        if (! $stream) {
            return;
        }
        try {
            $data = stream_get_contents($stream);
            $img = @imagecreatefromstring($data);
            if (! $img) {
                return;
            }
            $w = imagesx($img);
            $h = imagesy($img);
            $scale = min(1, 480 / max($w, $h));
            $tw = max(1, (int) round($w * $scale));
            $th = max(1, (int) round($h * $scale));
            $thumb = imagecreatetruecolor($tw, $th);
            imagefill($thumb, 0, 0, imagecolorallocate($thumb, 255, 255, 255));
            imagecopyresampled($thumb, $img, 0, 0, 0, 0, $tw, $th, $w, $h);
            ob_start();
            imagejpeg($thumb, null, 78);
            $jpeg = ob_get_clean();
            $path = 'thumbs/ws'.$ws->id.'/'.$blob->id.'.jpg'; // per blob: purging one copy must not remove another's
            Storage::disk('local')->put($path, $jpeg);
            $blob->update(['thumb_path' => $path]);
        } catch (Throwable $e) {
            Log::warning('Thumbnail failed', ['blob' => $blob->id, 'error' => $e->getMessage()]);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }
}
