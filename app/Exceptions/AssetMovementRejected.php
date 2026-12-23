<?php

namespace App\Exceptions;

use RuntimeException;

class AssetMovementRejected extends RuntimeException
{
    public function __construct(public readonly mixed $result)
    {
        parent::__construct('The asset movement could not be saved.');
    }
}
