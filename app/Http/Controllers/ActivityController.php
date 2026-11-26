<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\CurrentWorkspace;
use App\Models\Activity;
use Illuminate\Http\Request;
use Inertia\Inertia;

class ActivityController extends Controller
{
    use CurrentWorkspace;

    public function index(Request $r)
    {
        $ws = $this->ws($r);
        $manager = $r->user()->canManage($ws);
        $rows = Activity::with('user', 'device')->where('workspace_id', $ws->id)
            ->when(! $manager, fn ($q) => $q->where('user_id', $r->user()->id))
            ->orderByDesc('id')->limit(300)->get()
            ->map(fn ($a) => [
                'id' => $a->id, 'action' => $a->action, 'subject' => $a->subject, 'meta' => $a->meta,
                'user' => $a->user?->name, 'device' => $a->device?->name, 'ip' => $manager ? $a->ip : null,
                'at' => $a->created_at->toIso8601String(),
            ]);

        return Inertia::render('Activity/Index', ['rows' => $rows]);
    }
}
