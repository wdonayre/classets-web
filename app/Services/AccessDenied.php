<?php

namespace App\Services;

use RuntimeException;

class AccessDenied extends RuntimeException
{
    public function __construct(string $message = 'You can\'t change files in this folder.')
    {
        parent::__construct($message);
    }
}
