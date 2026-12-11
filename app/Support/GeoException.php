<?php

namespace App\Support;

class GeoException extends \RuntimeException
{
    public function __construct(public string $errorCode, string $message, public int $status)
    {
        parent::__construct($message);
    }
}
