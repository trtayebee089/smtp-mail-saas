<?php

namespace App\Support;

/**
 * Reads an uploaded CSV text the way the Node API did (csv-parse with columns, skip_empty_lines, trim, bom):
 * the first row is the header, names are lower-cased with spaces as underscores, empty lines are skipped and
 * every value is trimmed. A row with a different number of columns than the header is refused.
 */
final class Csv
{
    /** @return list<array<string, string>> one array per data row, keyed by header name */
    public static function records(string $text): array
    {
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
        $fh = fopen('php://temp', 'r+');
        fwrite($fh, $text);
        rewind($fh);
        $header = null;
        $records = [];
        $line = 0;
        while (($row = fgetcsv($fh, null, ',', '"', '')) !== false) {
            $line++;
            if ($row === [null] || (count($row) === 1 && trim((string) $row[0]) === '')) {
                continue;                                          // empty line
            }
            $row = array_map(fn ($v) => trim((string) $v), $row);
            if ($header === null) {
                $header = array_map(fn ($c) => preg_replace('/\s+/', '_', strtolower($c)), $row);

                continue;
            }
            if (count($row) !== count($header)) {
                fclose($fh);
                throw ApiError::badRequest('CSV could not be parsed: Invalid Record Length: columns length is '.count($header).', got '.count($row)." on line $line");
            }
            $records[] = array_combine($header, $row);
        }
        fclose($fh);

        return $records;
    }

    /**
     * Writes CSV text the way the Node API did (csv-stringify): a header line, then one line per row, "\n"
     * line endings, and a field is quoted only when it holds a comma, a quote or a line break.
     *
     * @param  list<string>|array<string, string>  $columns  keys to write, or key => header label
     * @param  iterable<array<string, mixed>>  $rows
     */
    public static function stringify(iterable $rows, array $columns, bool $header = true): string
    {
        $keys = array_is_list($columns) ? $columns : array_keys($columns);
        $labels = array_is_list($columns) ? $columns : array_values($columns);
        $cell = function (mixed $v): string {
            if ($v === null) {
                return '';
            }
            if (is_bool($v)) {
                return $v ? '1' : '';
            }
            $s = (string) $v;

            return preg_match('/[",\r\n]/', $s) ? '"'.str_replace('"', '""', $s).'"' : $s;
        };
        $out = $header ? implode(',', array_map($cell, $labels))."\n" : '';
        foreach ($rows as $row) {
            $out .= implode(',', array_map(fn ($k) => $cell($row[$k] ?? null), $keys))."\n";
        }

        return $out;
    }
}
