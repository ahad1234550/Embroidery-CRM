<?php

namespace App\Core;

/** A report: title, period, generation time and a table of text cells. */
final class Report
{
    /** @var list<list<string>> */
    public array $rows = [];

    public string $note = '';

    public bool $hasTotal = false;

    /** @var list<Report> further tables shown and exported below this one */
    public array $sections = [];

    public readonly string $generatedAt;

    /**
     * @param  list<string>  $columns
     * @param  list<int>  $numeric  indexes of right-aligned columns
     */
    public function __construct(public readonly string $title, public readonly string $period, public readonly array $columns, public readonly array $numeric = [])
    {
        $this->generatedAt = Dates::now();
    }

    public function add(string|int|null ...$cells): void
    {
        $this->rows[] = array_map(fn ($c) => (string) $c, $cells);
    }

    public function total(string|int|null ...$cells): void
    {
        if ($this->rows !== []) {
            $this->add(...$cells);
            $this->hasTotal = true;
        }
    }

    public function isEmpty(): bool
    {
        return $this->rows === [];
    }
}
