<?php

namespace App\Support;

use RuntimeException;

/**
 * Port of AppError (apps/api/src/lib/errors.ts). Rendered as { error, message, details? } with its status,
 * by the handler in bootstrap/app.php.
 */
class ApiError extends RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly mixed $details = null,
    ) {
        parent::__construct($message);
    }

    public static function badRequest(string $message, mixed $details = null): self
    {
        return new self(400, 'bad_request', $message, $details);
    }

    public static function notFound(string $what = 'Resource'): self
    {
        return new self(404, 'not_found', "$what not found");
    }

    public static function conflict(string $message, mixed $details = null): self
    {
        return new self(409, 'conflict', $message, $details);
    }

    public static function forbidden(string $message = 'Insufficient permissions'): self
    {
        return new self(403, 'forbidden', $message);
    }

    public static function unauthorized(string $message = 'Authentication required'): self
    {
        return new self(401, 'unauthorized', $message);
    }
}
