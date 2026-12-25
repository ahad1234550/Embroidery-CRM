<?php

namespace App\Core;

use DateTimeImmutable;

/**
 * A reporting week of seven days. Bonus and payments: Saturday–Friday, normally paid the following Saturday (spec §11).
 * Embroidery stock: Sunday–Saturday (rule S5).
 */
final class WeekPeriod
{
    private function __construct(public readonly string $start) {}

    public static function for(string $date): self
    {
        $dayOfWeek = (int) (new DateTimeImmutable($date))->format('w');   // 0 = Sunday … 6 = Saturday

        return new self(Dates::addDays($date, -(($dayOfWeek + 1) % 7)));
    }

    public static function forStock(string $date): self
    {
        return new self(Dates::addDays($date, -(int) (new DateTimeImmutable($date))->format('w')));
    }

    public function end(): string
    {
        return Dates::addDays($this->start, 6);
    }

    public function usualPaymentDay(): string
    {
        return Dates::addDays($this->start, 7);
    }

    public function contains(string $date): bool
    {
        return $date >= $this->start && $date <= $this->end();
    }

    public function next(): self
    {
        return new self(Dates::addDays($this->start, 7));
    }

    public function previous(): self
    {
        return new self(Dates::addDays($this->start, -7));
    }

    public function __toString(): string
    {
        $day = fn (string $date) => Dates::show($date).' ('.(new DateTimeImmutable($date))->format('D').')';

        return $day($this->start).' to '.$day($this->end());
    }
}
