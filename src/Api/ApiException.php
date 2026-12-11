<?php

namespace Elcreator\aAnalytics\Api;

/**
 * A refusal an agent or API client can act on: a stable `error` code, a readable message, the
 * HTTP status for sApi, and per-field messages for a bad argument.
 */
final class ApiException extends \RuntimeException
{
    /** @param array<string, string> $errors */
    public function __construct(
        public readonly string $error,
        string $message,
        public readonly int $status = 422,
        public readonly array $errors = [],
    ) {
        parent::__construct($message, $status);
    }

    public static function field(string $field, string $message): self
    {
        return new self('invalid_' . $field, $message, 422, [$field => $message]);
    }
}
