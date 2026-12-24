<?php

namespace App\Core;

/**
 * Pending stock of one item, day by day (rule S3): everything added minus everything given, up to and including a date.
 * Stock added and stock given are maps of ISO date => quantity in hundredths. Prices are in paisa.
 */
final class StockLedger
{
    /**
     * @param  array<string, int>  $added
     * @param  array<string, int>  $given
     * @return array<string, int> pending stock at the end of every date on which something happened, oldest first
     */
    public static function balances(array $added, array $given): array
    {
        $dates = array_unique([...array_keys($added), ...array_keys($given)]);
        sort($dates);
        $balance = 0;
        $result = [];
        foreach ($dates as $date) {
            $result[$date] = $balance += ($added[$date] ?? 0) - ($given[$date] ?? 0);
        }

        return $result;
    }

    /** The most that can still be given on $date without pending stock going below zero on that date or any later one. */
    public static function available(array $added, array $given, string $date): int
    {
        $onDate = 0;
        $later = [];
        foreach (self::balances($added, $given) as $d => $balance) {
            if ($d <= $date) {
                $onDate = $balance;
            } else {
                $later[] = $balance;
            }
        }

        return max(0, min([$onDate, ...$later]));
    }

    /** First date on which more has been given than was in stock, or null. */
    public static function firstShortage(array $added, array $given): ?string
    {
        foreach (self::balances($added, $given) as $date => $balance) {
            if ($balance < 0) {
                return $date;
            }
        }

        return null;
    }

    /**
     * Prices of stock given: the stock added first is given first, at the price it was bought for (rule S4).
     *
     * @param  list<array{int, int}>  $added  [quantity, price] of every addition of one item, oldest first
     * @param  int  $alreadyGiven  quantity given before the first of $given
     * @param  list<int>  $given  quantities given, oldest first
     * @return list<list<array{int, int}>> for each quantity given, the [quantity, price] parts it consists of
     */
    public static function priceParts(array $added, int $alreadyGiven, array $given): array
    {
        $layer = 0;
        $used = 0;   // already taken from the current layer
        $take = function (int $quantity) use ($added, &$layer, &$used): array {
            $parts = [];
            while ($quantity > 0 && isset($added[$layer])) {
                [$size, $price] = $added[$layer];
                $part = min($quantity, $size - $used);
                if ($part > 0) {
                    $parts[] = [$part, $price];
                }
                $quantity -= $part;
                $used += $part;
                if ($used === $size) {
                    $layer++;
                    $used = 0;
                }
            }

            return self::merge($parts);
        };
        $take($alreadyGiven);

        return array_map($take, $given);
    }

    /**
     * Joins neighbouring parts with the same price.
     *
     * @param  list<array{int, int}>  $parts
     * @return list<array{int, int}>
     */
    public static function merge(array $parts): array
    {
        $result = [];
        foreach ($parts as [$quantity, $price]) {
            $last = count($result) - 1;
            if ($last >= 0 && $result[$last][1] === $price) {
                $result[$last][0] += $quantity;
            } else {
                $result[] = [$quantity, $price];
            }
        }

        return $result;
    }

    /** Total price in paisa of [quantity, price] parts, rounded once at the end (rule D4). */
    public static function total(array $parts): int
    {
        return Num::divideRounded(array_sum(array_map(fn ($p) => $p[0] * $p[1], $parts)), 100);
    }
}
