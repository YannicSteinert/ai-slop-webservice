<?php

declare(strict_types=1);

namespace bapersbw\Exceptions;

/**
 * Invalid input, reported per field so a front-end can show each message next
 * to its form field. Rendered by the kernel as
 *
 *   422 {"error": "Validation failed.", "status": 422, "errors": {"name": "Required."}}
 *
 * Throw it from a handler (or a module service) after checking the input:
 *
 *   $errors = [];
 *   if ($name === '') { $errors['name'] = 'Required.'; }
 *   ValidationException::throwIf($errors);
 */
final class ValidationException extends HttpException
{
    /** @param array<string, string> $errors field => message */
    public function __construct(
        private readonly array $errors,
        string $message = 'Validation failed.',
    ) {
        parent::__construct(422, $message);
    }

    /** @param array<string, string> $errors */
    public static function throwIf(array $errors): void
    {
        if ($errors !== []) {
            throw new self($errors);
        }
    }

    /** @return array<string, string> */
    public function errors(): array
    {
        return $this->errors;
    }
}
