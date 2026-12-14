<?php

namespace App\Exceptions;

use RuntimeException;

class MetadataNotTranslatedException extends RuntimeException
{
    public function __construct(public readonly array $traserResponse)
    {
        parent::__construct('metadata is in an unknown format and cannot be processed');
    }
}
