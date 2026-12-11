<?php

namespace App\Support;

use RuntimeException;

/** Erreur métier avec code stable et statut HTTP (409 conflit, 422 règle, 403 droit). */
class DomainError extends RuntimeException
{
    public function __construct(public string $errorCode, string $message, public int $status = 422)
    {
        parent::__construct($message);
    }

    public static function conflict(string $code, string $msg): self
    {
        return new self($code, $msg, 409);
    }

    public static function rule(string $code, string $msg): self
    {
        return new self($code, $msg, 422);
    }

    public static function forbidden(string $code, string $msg): self
    {
        return new self($code, $msg, 403);
    }
}
