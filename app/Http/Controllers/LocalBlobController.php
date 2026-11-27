<?php

namespace App\Http\Controllers;

use App\Models\Blob;
use App\Storage\LocalBlobStore;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * The local stand-in for R2's presigned URLs. Both routes require a valid, unexpired
 * signature for exactly one object key (see LocalBlobStore).
 */
class LocalBlobController extends Controller
{
    private function key(Request $r): string
    {
        $key = (string) $r->query('k');
        // Readable keys ("Photos/beach.jpg", ".uploads/<id>") or old "f/<xx>/<sha256>". The link is
        // signed for this exact key; still refuse anything that could leave the storage folder.
        abort_if($key === '' || str_starts_with($key, '/') || str_contains($key, "\0") || str_contains($key, '\\')
            || in_array('..', explode('/', $key), true), 404);

        return $key;
    }

    private function prefix(Request $r): string
    {
        $p = (string) $r->query('p');
        abort_unless(preg_match('/^(ws\d+|builtin)$/', $p), 404);

        return $p;
    }

    public function put(Request $r)
    {
        $key = $this->key($r);
        $expected = (int) $r->query('s');
        $target = LocalBlobStore::absolute($this->prefix($r), $key);
        @mkdir(dirname($target), 0775, true);
        $tmp = $target.'.part-'.bin2hex(random_bytes(4));

        $in = $r->getContent(true); // streams the request body without loading it into memory
        $out = fopen($tmp, 'wb');
        $written = stream_copy_to_stream($in, $out, $expected + 1);
        fclose($in);
        fclose($out);

        $hash = (string) $r->query('h', str_starts_with($key, 'f/') ? basename($key) : '');
        if ($written !== $expected || ($hash !== '' && hash_file('sha256', $tmp) !== $hash)) {
            @unlink($tmp);

            return response('Size or hash does not match the link.', 422);
        }
        rename($tmp, $target);

        return response('', 200);
    }

    public function get(Request $r)
    {
        $key = $this->key($r);
        $path = LocalBlobStore::absolute($this->prefix($r), $key);
        abort_unless(is_file($path), 404);
        $name = str_replace(['"', "\r", "\n", '/', '\\'], '_', (string) $r->query('n', basename($key)));

        return response()->download($path, $name, ['Cache-Control' => 'private, max-age=0']);
    }

    public function thumb(Request $r, int $blob)
    {
        $b = Blob::findOrFail($blob);
        abort_unless($b->thumb_path && Storage::disk('local')->exists($b->thumb_path), 404);

        return response()->file(Storage::disk('local')->path($b->thumb_path), [
            'Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=3600',
        ]);
    }
}
