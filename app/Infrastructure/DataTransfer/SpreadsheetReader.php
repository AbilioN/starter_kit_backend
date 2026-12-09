<?php

namespace App\Infrastructure\DataTransfer;

use DateInterval;
use DateTimeInterface;
use OpenSpout\Reader\CSV\Options as CsvOptions;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\ReaderInterface;
use OpenSpout\Reader\XLSX\Options as XlsxOptions;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;

/**
 * Reads the first sheet of an XLSX file, or a CSV file, row by row.
 *
 * CSV is where the surprises are, and both are guessed from the bytes rather
 * than asked: the person exporting from Excel did not choose them and would
 * not know the answer.
 *  - **Delimiter.** Excel set to Portuguese, Spanish or French writes `;`,
 *    because `,` is their decimal separator. A reader that assumes `,` sees
 *    every row as one column.
 *  - **Encoding.** The same Excel writes Windows-1252 unless told otherwise,
 *    and "João" read as UTF-8 is a validation error at best and "Jo�o" in the
 *    database at worst.
 *
 * Empty rows are preserved while reading so that the row number given back
 * is the one the person sees in their spreadsheet, then skipped.
 */
class SpreadsheetReader
{
    /**
     * @return \Generator<int, array{0: int, 1: array<int, mixed>}> [row number, cells]
     */
    public function rows(string $absolutePath, string $format): \Generator
    {
        $reader = $this->open($absolutePath, $format);

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                $number = 0;

                foreach ($sheet->getRowIterator() as $row) {
                    $number++;
                    $cells = array_map(fn ($cell) => $this->normalise($cell), $row->toArray());

                    if ($this->isEmpty($cells)) {
                        continue;
                    }

                    yield [$number, $cells];
                }

                // The first sheet only. A workbook's other sheets are usually
                // lookups or notes, and importing them silently would be worse
                // than ignoring them visibly — the mapping screen shows which
                // columns were read.
                break;
            }
        } finally {
            $reader->close();
        }
    }

    private function open(string $absolutePath, string $format): ReaderInterface
    {
        if ($format === 'xlsx') {
            $options = new XlsxOptions;
            $options->SHOULD_FORMAT_DATES = false;
            $options->SHOULD_PRESERVE_EMPTY_ROWS = true;
            $reader = new XlsxReader($options);
        } else {
            $sample = (string) file_get_contents($absolutePath, false, null, 0, 65536);

            $options = new CsvOptions;
            $options->SHOULD_PRESERVE_EMPTY_ROWS = true;
            $options->FIELD_DELIMITER = $this->delimiter($sample);
            $options->ENCODING = $this->encoding($sample);
            $reader = new CsvReader($options);
        }

        $reader->open($absolutePath);

        return $reader;
    }

    private function delimiter(string $sample): string
    {
        // Counted on the first line only, outside quotes: the header is the
        // one line guaranteed to have every separator and no free text.
        $firstLine = strtok(preg_replace('/"[^"]*"/', '', $sample) ?? $sample, "\r\n") ?: '';

        $counts = [
            ';' => substr_count($firstLine, ';'),
            ',' => substr_count($firstLine, ','),
            "\t" => substr_count($firstLine, "\t"),
            '|' => substr_count($firstLine, '|'),
        ];

        arsort($counts);

        return reset($counts) > 0 ? (string) array_key_first($counts) : ',';
    }

    private function encoding(string $sample): string
    {
        if (str_starts_with($sample, "\xFF\xFE")) {
            return 'UTF-16LE';
        }

        if (str_starts_with($sample, "\xFE\xFF")) {
            return 'UTF-16BE';
        }

        // A 64 KiB sample can end in the middle of a multi-byte character;
        // dropping the last three bytes keeps a valid UTF-8 file from being
        // misread as Windows-1252 because of where the sample was cut.
        $trimmed = strlen($sample) >= 65536 ? substr($sample, 0, -3) : $sample;

        return mb_check_encoding($trimmed, 'UTF-8') ? 'UTF-8' : 'Windows-1252';
    }

    private function normalise(mixed $cell): mixed
    {
        if ($cell instanceof DateTimeInterface) {
            return $cell->format('Y-m-d\TH:i:s');
        }

        if ($cell instanceof DateInterval) {
            return sprintf('1899-12-30T%02d:%02d:%02d', $cell->h + $cell->d * 24, $cell->i, $cell->s);
        }

        if (is_string($cell)) {
            return trim($cell) === '' ? null : $cell;
        }

        return $cell;
    }

    /** @param array<int, mixed> $cells */
    private function isEmpty(array $cells): bool
    {
        foreach ($cells as $cell) {
            if ($cell !== null && $cell !== '') {
                return false;
            }
        }

        return true;
    }
}
