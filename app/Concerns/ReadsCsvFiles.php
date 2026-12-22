<?php

namespace App\Concerns;

use Generator;
use SplFileObject;

/**
 * Reads the rows of a CSV file as it is exported by spreadsheets: the separator (comma, semicolon or tab) is detected
 * from the first line, a UTF-8 byte order mark is dropped, and a file that is not UTF-8 is read as Windows-1250, the
 * encoding Excel saves Hungarian text in.
 */
trait ReadsCsvFiles
{
    /**
     * The separators recognised, in the order they win a tie.
     *
     * @var list<string>
     */
    private static array $csvDelimiters = [',', ';', "\t"];

    /**
     * The separator used most often in the first line of the file.
     */
    public static function detectCsvDelimiter(string $path): string
    {
        $file = new SplFileObject($path);
        $firstLine = (string) $file->fgets();

        // On a tie (e.g. an empty file) the earlier one of the list wins.
        $bestDelimiter = self::$csvDelimiters[0];
        $bestCount = -1;

        foreach (self::$csvDelimiters as $delimiter) {
            $count = substr_count($firstLine, $delimiter);

            if ($count > $bestCount) {
                [$bestDelimiter, $bestCount] = [$delimiter, $count];
            }
        }

        return $bestDelimiter;
    }

    /**
     * Whether the text of the file is UTF-8, judged by its beginning.
     */
    public static function isUtf8CsvFile(string $path): bool
    {
        $sample = (string) file_get_contents($path, length: 65536);

        // The sample may end in the middle of a multibyte character: drop an incomplete last character.
        return mb_check_encoding($sample, 'UTF-8') || mb_check_encoding(mb_strcut($sample, 0, strlen($sample) - 3, 'UTF-8'), 'UTF-8');
    }

    /**
     * The rows of the file, header included, each a list of trimmed UTF-8 cells. Empty lines are left out; the keys
     * are the line numbers, counted from 1.
     *
     * @return Generator<int, list<string>>
     */
    public static function readCsvRows(string $path, ?string $delimiter = null): Generator
    {
        $delimiter ??= self::detectCsvDelimiter($path);
        $isUtf8 = self::isUtf8CsvFile($path);

        $file = new SplFileObject($path);
        $file->setFlags(SplFileObject::READ_CSV | SplFileObject::SKIP_EMPTY | SplFileObject::READ_AHEAD | SplFileObject::DROP_NEW_LINE);
        $file->setCsvControl($delimiter, '"', '');

        foreach ($file as $index => $cells) {
            if (! is_array($cells) || $cells === [null]) {
                continue;
            }

            $cells = array_values(array_map(function (?string $cell) use ($isUtf8): string {
                $cell = (string) $cell;

                if (! $isUtf8) {
                    $cell = (string) iconv('CP1250', 'UTF-8//IGNORE', $cell);
                }

                return trim($cell);
            }, $cells));

            if ($index === 0) {
                $cells[0] = (string) preg_replace('/^\x{FEFF}/u', '', $cells[0]);
            }

            if (implode('', $cells) === '') {
                continue;
            }

            yield $index + 1 => $cells;
        }
    }
}
