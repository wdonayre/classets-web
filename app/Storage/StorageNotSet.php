<?php

namespace App\Storage;

use RuntimeException;

/** The workspace has no cloud storage yet and this server does not keep files itself. */
class StorageNotSet extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Cloud storage isn\'t set up for this workspace yet. The owner connects an R2 bucket in Settings.');
    }
}
