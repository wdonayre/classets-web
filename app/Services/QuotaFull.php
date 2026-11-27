<?php

namespace App\Services;

use RuntimeException;

/** The workspace's built-in storage limit would be passed. Sent to clients as 403 {"error":"quota_full"}. */
class QuotaFull extends RuntimeException
{
    public function __construct(public int $used, public int $limit)
    {
        parent::__construct('Your '.Quota::human($limit).' of built-in storage is full. Empty the trash or delete files you no longer need to keep uploading.');
    }

    /** @return array{error:string, message:string, used:int, limit:int} */
    public function body(): array
    {
        return ['error' => 'quota_full', 'message' => $this->getMessage(), 'used' => $this->used, 'limit' => $this->limit];
    }
}
