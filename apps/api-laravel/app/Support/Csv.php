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
}
