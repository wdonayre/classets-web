<?php

namespace App\Services;

use InvalidArgumentException;

class Mismatch extends InvalidArgumentException
{
    public function __construct()
    {
        parent::__construct('The uploaded bytes do not match the announced size or hash.');
    }
}
