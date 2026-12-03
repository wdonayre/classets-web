<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Activity;
use App\Models\Device;
use App\Models\FileVersion;
use App\Services\Access;
use App\Services\DirectKey;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Direct sync (app docs/direct-sync.md): the server introduces devices and signs tickets; the bytes
 * go straight between the devices, end-to-end encrypted with their keys.
 */
class DirectController extends Controller
{
    /** A hello older than this means the device is probably not running. */
    public const FRESH = 120;

    public const TICKET_TTL = 600;

    public function __construct(private Access $access) {}

    private function device(Request $r): Device
    {
        return $r->attributes->get('device');
    }

    /** The device is running and listening for peers at these addresses. */
    public function hello(Request $r): JsonResponse
    {
        $data = $r->validate([
            'port' => 'required|integer|min:1|max:65535',
            'addresses' => 'array|max:8',
            'addresses.*' => 'ip',
        ]);
        $d = $this->device($r);
        if ($d->kind === 'mobile') {
            return response()->json(['error' => 'forbidden'], 403);
        }
        $d->forceFill(['direct' => [
            'port' => (int) $data['port'],
            'addresses' => array_values(array_unique($data['addresses'] ?? [])),
            'public_ip' => $r->ip(),
            'at' => now()->timestamp,
        ]])->saveQuietly();

        return response()->json(['ok' => true, 'server_key' => DirectKey::publicB64()]);
    }

    /** Permission to fetch one version from another device, plus who might have it. */
    public function ticket(Request $r): JsonResponse
    {
        $d = $this->device($r);
        $v = FileVersion::with('file.folder', 'blob')->find($r->integer('version_id'));
        if (! $v || $v->file->workspace_id !== $d->workspace_id || ! $this->access->canView($d->user, $v->file->folder)) {
            return response()->json(['error' => 'not_found'], 404);
        }
        $folder = $v->file->folder;
        if ($d->kind === 'mobile' || ! $this->access->deviceSyncs($d, $folder)) {
            return response()->json(['error' => 'forbidden'], 403);
        }

        $peers = Device::with('user')->where('workspace_id', $d->workspace_id)->where('status', 'active')
            ->where('kind', 'desktop')->where('id', '!=', $d->id)->whereNotNull('direct')->get()
            ->filter(fn (Device $p) => ($p->direct['at'] ?? 0) >= now()->timestamp - self::FRESH
                && $this->access->deviceSyncs($p, $folder))
            ->values();

        $signed = DirectKey::sign([
            'v' => 1,
            'from' => $d->id,
            'from_key' => $d->public_key,
            'version_id' => $v->id,
            'sha256' => $v->blob->sha256,
            'size' => (int) $v->blob->size,
            'serve' => $peers->pluck('id')->all(),
            'exp' => now()->timestamp + self::TICKET_TTL,
        ]);

        return response()->json([
            ...$signed,
            'server_key' => DirectKey::publicB64(),
            'peers' => $peers->map(fn (Device $p) => [
                'device_id' => $p->id,
                'name' => $p->name,
                'public_key' => $p->public_key,
                'port' => $p->direct['port'],
                'addresses' => array_values(array_unique([...$p->direct['addresses'] ?? [], $p->direct['public_ip'] ?? null])),
            ])->filter(fn ($p) => $p['addresses'] !== [])->values(),
        ]);
    }

    /** The requester got the bytes from a peer: log it. */
    public function done(Request $r): JsonResponse
    {
        $data = $r->validate([
            'version_id' => 'required|integer',
            'from_device_id' => 'required|string|max:64',
            'bytes' => 'required|integer|min:0',
        ]);
        $d = $this->device($r);
        $v = FileVersion::with('file')->find($data['version_id']);
        $from = Device::where('id', $data['from_device_id'])->where('workspace_id', $d->workspace_id)->first();
        if (! $v || ! $from || $v->file->workspace_id !== $d->workspace_id) {
            return response()->json(['error' => 'not_found'], 404);
        }
        Activity::record($d->workspace, 'file.moved_directly', $v->file->path,
            ['version' => $v->number, 'size' => (int) $data['bytes'], 'from' => $from->name, 'to' => $d->name], $d->user, $d);

        return response()->json(['ok' => true]);
    }
}
