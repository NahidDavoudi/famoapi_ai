<?php

namespace App\Core;

use RuntimeException;
use Throwable;

class ApiException extends RuntimeException
{
    /**
     * @param array<string, list<string>>|null $errors Optional per-field validation errors
     */
    public function __construct(
        string $message,
        private int $httpStatus,
        private string $errorCode,
        ?Throwable $previous = null,
        private ?array $errors = null
    ) {
        parent::__construct($message, $httpStatus, $previous);
    }

    public function getHttpStatus(): int
    {
        return $this->httpStatus;
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    /**
     * @return array<string, list<string>>|null
     */
    public function getErrors(): ?array
    {
        return $this->errors;
    }
}
