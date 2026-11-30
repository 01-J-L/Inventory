<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Carries field errors from the Validator back to the user.
 * HTML requests are redirected back with the errors and old input flashed;
 * JSON requests receive 422 with {"errors": {...}}.
 */
final class ValidationException extends RuntimeException
{
    /**
     * @param array<string, list<string>> $errors
     * @param array<string, mixed> $oldInput
     */
    public function __construct(private array $errors, private array $oldInput = [])
    {
        parent::__construct('The submitted data is invalid.', 422);
    }

    /** @return array<string, list<string>> */
    public function errors(): array
    {
        return $this->errors;
    }

    /** @return array<string, mixed> */
    public function oldInput(): array
    {
        return $this->oldInput;
    }
}
