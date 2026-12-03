<?php

namespace App\Services;

use RuntimeException;

/** The version lives on devices only ("Direct only" folder); the server has no copy to hand out. */
class NotStored extends RuntimeException {}
