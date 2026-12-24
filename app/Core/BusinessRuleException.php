<?php

namespace App\Core;

use RuntimeException;

/** A business-rule violation with messages suitable for showing to the user. */
class BusinessRuleException extends RuntimeException
{
    /** @var list<string> */
    public readonly array $messages;

    /** @param string|list<string> $messages */
    public function __construct(string|array $messages)
    {
        $this->messages = array_values((array) $messages) ?: ['The operation was not allowed.'];
        parent::__construct(implode("\n", $this->messages));
    }
}
