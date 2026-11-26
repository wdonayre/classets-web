<?php

namespace App\Services;

use RuntimeException;

class Conflict extends RuntimeException
{
    public function __construct(public ?int $currentVersionId)
    {
        parent::__construct('The file changed since you last saw it.');
    }
}
