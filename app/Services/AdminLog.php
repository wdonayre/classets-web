<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class AdminLog
{
    public static function record(string $action, ?string $target = null, array $meta = []): void
    {
        DB::table('admin_log')->insert([
            'user_id' => auth()->id() ?? 0, 'action' => $action, 'target' => $target,
            'meta' => $meta ? json_encode($meta) : null, 'ip' => request()?->ip(), 'created_at' => now(),
        ]);
    }
}
