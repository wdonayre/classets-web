<?php

namespace App\Services;

use RuntimeException;

class AccessDenied extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('You can\'t change files in this folder.');
    }
}
