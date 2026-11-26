<?php

namespace App\Services;

use App\Models\Device;
use App\Models\DeviceFolderRule;
use App\Models\Folder;
use App\Models\FolderAccess;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Collection;

/**
 * Every "who may see / sync what" decision lives here, so the web pages and the sync API
 * can never disagree.
 */
class Access
{
    // No caching across calls on purpose: controllers can outlive a request (tests, Octane),
    // and a stale "no access" answer would be a security bug in the other direction too.

    public function role(User $user, Workspace $ws): ?string
    {
        return $user->roleIn($ws);
    }

    /** edit | view | none for this person on this folder (inherits from the nearest ancestor). */
    public function level(User $user, Folder $folder): string
    {
        $ws = Workspace::find($folder->workspace_id);
        if (in_array($user->roleIn($ws), ['owner', 'admin'], true)) {
            return 'edit';
        }
        foreach ($folder->lineage() as $f) {
            $level = FolderAccess::where('folder_id', $f->id)->where('user_id', $user->id)->value('level');
            if ($level) {
                return $level;
            }
        }

        return 'none';
    }

    public function canView(User $user, Folder $folder): bool
    {
        return $folder->effectiveTravel() !== 'hidden' || $user->canManage(Workspace::find($folder->workspace_id))
            ? in_array($this->level($user, $folder), ['edit', 'view'], true)
            : false;
    }

    public function canEdit(User $user, Folder $folder): bool
    {
        return $this->level($user, $folder) === 'edit';
    }

    /** Can this folder's files be copied onto a device at all? */
    public function travelsToDevices(Folder $folder): bool
    {
        return in_array($folder->effectiveTravel(), ['cloud_direct', 'direct_only'], true);
    }

    /** sync | on_demand | off for this device on this folder (nearest explicit rule, default sync). */
    public function deviceMode(Device $device, Folder $folder): string
    {
        foreach ($folder->lineage() as $f) {
            $mode = DeviceFolderRule::where('device_id', $device->id)->where('folder_id', $f->id)->value('mode');
            if ($mode) {
                return $mode;
            }
        }

        return 'sync';
    }

    /**
     * Folders a device may hold, with their effective rules. Mobile companions never sync,
     * so they get an empty list here and use /browse instead.
     *
     * @return Collection<int, array{id:int,path:string,access:string,travel:string,mode:string}>
     */
    public function deviceFolders(Device $device): Collection
    {
        $user = $device->user;

        return Folder::where('workspace_id', $device->workspace_id)->orderBy('path')->get()
            ->filter(fn (Folder $f) => $this->travelsToDevices($f) && in_array($this->level($user, $f), ['edit', 'view'], true))
            ->map(fn (Folder $f) => [
                'id' => $f->id,
                'path' => $f->path,
                'access' => $this->level($user, $f),
                'travel' => $f->effectiveTravel(),
                'mode' => $device->kind === 'mobile' ? 'off' : $this->deviceMode($device, $f),
            ])->values();
    }

    /** Is a file at this folder delivered to this device by /changes? */
    public function deviceSyncs(Device $device, Folder $folder): bool
    {
        return $device->kind !== 'mobile'
            && $this->travelsToDevices($folder)
            && in_array($this->level($device->user, $folder), ['edit', 'view'], true)
            && $this->deviceMode($device, $folder) === 'sync';
    }
}
