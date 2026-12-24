<?php

namespace App\Http\Controllers;

use App\Core\BusinessRuleException;
use App\Core\Dates;
use Illuminate\Http\Request;

abstract class Controller
{
    /** A date chosen on a filter bar; anything unusable falls back to the default. */
    protected function filterDate(Request $request, string $field = 'date', ?string $default = null): string
    {
        $value = $request->query($field);

        return Dates::isValid($value) ? $value : ($default ?? Dates::today());
    }

    /** A record id from a form or link; 0 (which never exists) for anything that is not a proper id. */
    protected function id(Request $request, string $field): int
    {
        return filter_var($request->input($field), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
    }

    /** A date that is about to be saved: it must be valid, never guessed. */
    protected function requireDate(Request $request, string $field, string $label): string
    {
        $value = $request->input($field);

        return Dates::isValid($value) ? $value : throw new BusinessRuleException("$label: choose a valid date.");
    }

    protected function optionalDate(Request $request, string $field, string $label): ?string
    {
        return $request->filled($field) ? $this->requireDate($request, $field, $label) : null;
    }
}
