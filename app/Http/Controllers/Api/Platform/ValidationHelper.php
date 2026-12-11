<?php

namespace App\Http\Controllers\Api\Platform;

use Illuminate\Validation\ValidationException;

class ValidationHelper
{
    public static function fail(string $field, string $message): ValidationException
    {
        return ValidationException::withMessages([$field => [$message]]);
    }
}
