<?php

namespace App\Core;

final class ValidationResult
{
    /** @var list<string> */
    public array $errors = [];

    /** @var list<string> */
    public array $warnings = [];

    public function isValid(): bool
    {
        return $this->errors === [];
    }

    public function throwIfInvalid(): void
    {
        if ($this->errors !== []) {
            throw new BusinessRuleException($this->errors);
        }
    }
}
