<?php

namespace App\Infrastructure\DataTransfer;

use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\CSV\Options as CsvOptions;
use OpenSpout\Writer\CSV\Writer as CsvWriter;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use RuntimeException;
use ZipArchive;

/**
 * Writes the finished export: a spreadsheet inside an AES-256 encrypted ZIP.
 *
 * ## Why a ZIP, and why AES
 *
 * Neither XLSX nor CSV can carry a password that means anything — Excel's
 * "protect sheet" stops nobody who opens the file in anything else. A ZIP
 * can, and AES-256 is the encryption in it that is not broken: the older
 * "ZipCrypto" opens in every built-in extractor precisely because it is weak
 * enough to be cracked in minutes. The cost of choosing the real one is that
 * Windows Explorer and macOS Archive Utility cannot open it; 7-Zip, WinRAR,
 * Keka and The Unarchiver can. The panel says so next to the password.
 */
class ExportFileWriter
{
    /**
     * @param  array<int, string>  $header
     * @param  iterable<array<int, mixed>>  $rows
     */
    public function write(string $spreadsheetPath, string $format, array $header, iterable $rows): void
    {
        if ($format === 'xlsx') {
            $writer = new XlsxWriter;
        } else {
            $options = new CsvOptions;
            // With a BOM Excel reads the file as UTF-8; without one it guesses
            // the machine's code page and "João" becomes "JoÃ£o".
            $options->SHOULD_ADD_BOM = true;
            $writer = new CsvWriter($options);
        }

        $writer->openToFile($spreadsheetPath);

        try {
            $writer->addRow(Row::fromValues($header, (new Style)->setFontBold()));

            foreach ($rows as $row) {
                $writer->addRow(Row::fromValues($format === 'xlsx' ? $row : array_map(
                    // A formula in a CSV cell runs when the file is opened: a
                    // contact named "=HYPERLINK(...)" is the classic CSV
                    // injection. A leading apostrophe makes it text. Not for
                    // XLSX, where a string cell is never a formula and the
                    // apostrophe would simply be shown.
                    fn ($value) => is_string($value) && $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)
                        ? "'".$value
                        : $value,
                    $row,
                )));
            }
        } finally {
            $writer->close();
        }
    }

    public function encrypt(string $spreadsheetPath, string $entryName, string $zipPath, string $password): void
    {
        $zip = new ZipArchive;

        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not create the export archive.');
        }

        $zip->addFile($spreadsheetPath, $entryName);

        if (! $zip->setEncryptionName($entryName, ZipArchive::EM_AES_256, $password)) {
            $zip->close();

            throw new RuntimeException('This server cannot write AES-256 encrypted archives.');
        }

        if (! $zip->close()) {
            throw new RuntimeException('Could not write the export archive.');
        }
    }
}
