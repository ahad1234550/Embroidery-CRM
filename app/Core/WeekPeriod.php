<?php

namespace App\Core;

use DateTimeImmutable;

/** Saturday–Friday reporting week; the bonus is normally paid the following Saturday (spec §11). */
final class WeekPeriod
{
    private function __construct(public readonly string $start) {}

    public static function for(string $date): self
    {
        $dayOfWeek = (int) (new DateTimeImmutable($date))->format('w');   // 0 = Sunday … 6 = Saturday

        return new self(Dates::addDays($date, -(($dayOfWeek + 1) % 7)));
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
        return Dates::show($this->start).' (Sat) to '.Dates::show($this->end()).' (Fri)';
    }
}
