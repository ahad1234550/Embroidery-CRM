<?php

namespace App\Services;

use App\Core\Report;

/**
 * CSV export (spec §13): UTF-8 with a byte-order mark so spreadsheet programs show Unicode names correctly,
 * fields quoted when they contain commas, quotes or line breaks, and quotes doubled.
 */
final class CsvExporter
{
    public static function escape(string $v): string
    {
        // Text such as "=HYPERLINK(...)" typed into a name or note would run as a formula in a spreadsheet: neutralise it.
        if ($v !== '' && (str_contains("=+@\t\r", $v[0]) || ($v[0] === '-' && ! preg_match('/^-[\d,]*\.?\d+%?$/D', $v)))) {
            $v = "'".$v;
        }

        return preg_match('/[,"\r\n]|^ | $/', $v) ? '"'.str_replace('"', '""', $v).'"' : $v;
    }

    public static function toCsv(Report $r): string
    {
        $lines = [self::escape($r->title), self::escape('Period: '.$r->period), self::escape('Generated: '.$r->generatedAt)];
        if ($r->note !== '') {
            $lines[] = self::escape('Note: '.$r->note);
        }
        $lines[] = '';
        $lines[] = implode(',', array_map(self::escape(...), $r->columns));
        if ($r->isEmpty()) {
            $lines[] = '(No records for this period)';
        }
        foreach ($r->rows as $row) {
            $lines[] = implode(',', array_map(self::escape(...), $row));
        }

        $csv = "\xEF\xBB\xBF".implode("\r\n", $lines)."\r\n";
        foreach ($r->sections as $section) {
            $csv .= "\r\n".substr(self::toCsv($section), 3);   // without a second byte-order mark
        }

        return $csv;
    }

    public static function fileName(Report $r): string
    {
        return str_replace([' ', '/', '&'], ['_', '-', 'and'], $r->title).'_'.now()->format('Y-m-d_Hi').'.csv';
    }
}
