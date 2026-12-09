<?php

namespace App\Infrastructure\DataTransfer;

use SplFileObject;

/**
 * One JSON value per line: the working copy a chunk chain reads by position.
 *
 * Spreadsheets are converted to this once, when they are analysed. An XLSX
 * file can only be read from the top, so a chunk asking for rows 30,000 to
 * 30,500 of the original would parse thirty thousand rows to get there — a
 * hundred chunks would parse the file a hundred times. Typed values survive
 * (a number stays a number, a date is an ISO string), which is what lets
 * the cell parser leave them alone.
 */
class JsonLinesFile
{
    /** @param iterable<mixed> $values */
    public static function write(string $absolutePath, iterable $values): int
    {
        $handle = fopen($absolutePath, 'wb');
        $count = 0;

        try {
            foreach ($values as $value) {
                fwrite($handle, json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");
                $count++;
            }
        } finally {
            fclose($handle);
        }

        return $count;
    }

    /** @param array<int, mixed> $values */
    public static function append(string $absolutePath, array $values): void
    {
        if ($values === []) {
            if (! file_exists($absolutePath)) {
                touch($absolutePath);
            }

            return;
        }

        $buffer = '';

        foreach ($values as $value) {
            $buffer .= json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
        }

        file_put_contents($absolutePath, $buffer, FILE_APPEND | LOCK_EX);
    }

    /** @return array<int, mixed> up to $count values starting at index $from */
    public static function slice(string $absolutePath, int $from, int $count): array
    {
        $file = new SplFileObject($absolutePath, 'rb');
        $file->seek($from);

        $values = [];

        while ($count-- > 0 && ! $file->eof()) {
            $line = rtrim((string) $file->current(), "\r\n");
            $file->next();

            if ($line === '') {
                continue;
            }

            $values[] = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        }

        return $values;
    }

    /** @return \Generator<int, mixed> */
    public static function each(string $absolutePath): \Generator
    {
        $file = new SplFileObject($absolutePath, 'rb');

        while (! $file->eof()) {
            $line = rtrim((string) $file->current(), "\r\n");
            $file->next();

            if ($line !== '') {
                yield json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            }
        }
    }
}
