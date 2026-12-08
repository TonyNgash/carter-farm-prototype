<?php
declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

final class RegistrationException extends RuntimeException
{
    public function __construct(
        string $message,
        private array $errors = []
    ) {
        parent::__construct($message);
    }

    public function getErrors(): array
    {
        return $this->errors;
    }
}
