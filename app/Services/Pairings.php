<?php

namespace App\Services;

use App\Models\Activity;
use App\Models\Device;
use App\Models\DeviceFolderRule;
use App\Models\Pairing;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Device sign-in: a device shows a code, a person approves it on the web, the device gets its own token. */
class Pairings
{
    public const TTL = 600;

    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // no 0/O, 1/I

    public function start(array $data, ?string $ip): Pairing
    {
        do {
            $code = $this->code();
        } while (Pairing::where('user_code', $code)->exists());

        return Pairing::create([
            'user_code' => $code, 'name' => $data['name'], 'os' => $data['os'], 'kind' => $data['kind'] ?? 'desktop',
            'app_version' => $data['app_version'] ?? null, 'public_key' => $data['public_key'],
            'status' => 'pending', 'ip' => $ip, 'expires_at' => now()->addSeconds(self::TTL),
        ]);
    }

    private function code(): string
    {
        $c = '';
        for ($i = 0; $i < 8; $i++) {
            $c .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return substr($c, 0, 4).'-'.substr($c, 4);
    }

    public static function normalizeCode(string $code): string
    {
        $c = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code));

        return strlen($c) === 8 ? substr($c, 0, 4).'-'.substr($c, 4) : $c;
    }

    /** A member asks for their device; an owner or admin approves it later on the Devices page. */
    public function request(Pairing $p, Workspace $ws, User $user): void
    {
        $p->update(['status' => 'requested', 'workspace_id' => $ws->id, 'user_id' => $user->id]);
        Activity::record($ws, 'device.requested', $p->name, ['code' => $p->user_code], $user);
    }

    /**
     * Approve: creates the device for `$owner` (the person who will use it) and parks its token
     * on the pairing until the device collects it once.
     *
     * @param  array<int>  $folderIds  folders to sync; others are set to "off". Empty = everything allowed.
     */
    public function approve(Pairing $p, Workspace $ws, User $approver, User $owner, array $folderIds = []): Device
    {
        return DB::transaction(function () use ($p, $ws, $approver, $owner, $folderIds) {
            $token = Str::random(48);
            $device = Device::create([
                'workspace_id' => $ws->id, 'user_id' => $owner->id, 'name' => $p->name, 'os' => $p->os,
                'kind' => $p->kind, 'app_version' => $p->app_version, 'public_key' => $p->public_key,
                'token_hash' => hash('sha256', $token), 'status' => 'active', 'approved_by' => $approver->id,
            ]);
            if ($folderIds) {
                $all = app(Access::class)->deviceFolders($device);
                foreach ($all as $f) {
                    if (! str_contains($f['path'], '/')) { // top-level folders carry the rule
                        DeviceFolderRule::create(['device_id' => $device->id, 'folder_id' => $f['id'],
                            'mode' => in_array($f['id'], $folderIds, true) ? 'sync' : 'off']);
                    }
                }
            }
            $p->update(['status' => 'approved', 'workspace_id' => $ws->id, 'user_id' => $owner->id,
                'device_id' => $device->id, 'token_plain' => $token]);
            Activity::record($ws, 'device.approved', $device->name, ['for' => $owner->email], $approver, $device);

            return $device;
        });
    }

    public function deny(Pairing $p, User $by): void
    {
        $p->update(['status' => 'denied', 'token_plain' => null]);
        if ($p->workspace_id) {
            Activity::record(Workspace::find($p->workspace_id), 'device.denied', $p->name, [], $by);
        }
    }

    /** Hand the token to the device exactly once. */
    public function claim(Pairing $p): ?array
    {
        return DB::transaction(function () use ($p) {
            $p = Pairing::whereKey($p->id)->lockForUpdate()->first();
            if ($p->status !== 'approved' || ! $p->token_plain) {
                return null;
            }
            $token = $p->token_plain;
            $p->update(['status' => 'claimed', 'token_plain' => null]);
            $device = Device::find($p->device_id);

            return [
                'status' => 'approved', 'device_id' => $device->id, 'token' => $token,
                'user' => $device->user->only(['id', 'name', 'email']),
                'workspace' => $device->workspace->only(['id', 'name']),
            ];
        });
    }
}
