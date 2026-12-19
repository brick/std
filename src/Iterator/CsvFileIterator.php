<?php

declare(strict_types=1);

namespace Brick\Std\Iterator;

use Generator;
use InvalidArgumentException;
use IteratorAggregate;
use RuntimeException;

use function array_combine;
use function array_pad;
use function array_slice;
use function count;
use function fgetcsv;
use function fopen;
use function fread;
use function fseek;
use function ftell;
use function is_resource;
use function sprintf;
use function stream_get_meta_data;

/**
 * Iterator to read CSV files.
 *
 * Supports CSV files with & without header rows.
 * Skips a leading UTF-8 BOM on seekable streams. Non-seekable streams are read as supplied.
 * Skips empty lines, apart from the header row which must be the first line in the file.
 */
final class CsvFileIterator implements IteratorAggregate
{
    /**
     * The file pointer resource.
     *
     * @var resource
     */
    private $handle;

    /**
     * Whether the first row contains column names.
     *
     * - When true, rows will be returned as associative arrays of column name to value; every row must have the same
     *   number of columns, or an exception is thrown; empty rows are skipped.
     * - When false, rows will be returned as numeric arrays; rows are allowed to have different numbers of columns;
     *   empty rows are returned as empty arrays.
     */
    private bool $headerRow;

    /**
     * Whether to allow less columns than the header row. Only relevant when $headerRow === true.
     *
     * - when false, an exception is thrown when a row has less columns than the header row
     * - when true, missing columns are replaced with null values instead
     */
    private bool $allowLessColumns = false;

    /**
     * Whether to allow more columns than the header row. Only relevant when $headerRow === true.
     *
     * - when false, an exception is thrown when a row has more columns than the header row
     * - when true, extra columns are ignored instead
     */
    private bool $allowMoreColumns = false;

    /**
     * The field delimiter (one character only).
     */
    private string $delimiter;

    /**
     * The field enclosure character (one character only).
     */
    private string $enclosure;

    /**
     * The escape character (one character only).
     */
    private string $escape;

    /**
     * Class constructor.
     *
     * @param resource|string $file      The CSV file path, or an open file pointer.
     *                                   If a file pointer is given, it must be at the beginning of the file.
     * @param bool            $headerRow Whether the first row contains the column names.
     * @param string          $delimiter The field delimiter character.
     * @param string          $enclosure The field enclosure character.
     * @param string          $escape    The escape character.
     *
     * @throws InvalidArgumentException If the file cannot be opened.
     */
    public function __construct($file, bool $headerRow = false, string $delimiter = ',', string $enclosure = '"', string $escape = '\\')
    {
        if (is_resource($file)) {
            $this->handle = $file;
        } else {
            $this->handle = @fopen($file, 'rb');

            if ($this->handle === false) {
                throw new InvalidArgumentException('Cannot open file for reading: ' . $file);
            }
        }

        $this->headerRow = $headerRow;
        $this->delimiter = $delimiter;
        $this->enclosure = $enclosure;
        $this->escape = $escape;
    }

    public function allowLessColumns(): void
    {
        if (! $this->headerRow) {
            throw new RuntimeException('This method is only available when using header rows.');
        }

        $this->allowLessColumns = true;
    }

    public function allowMoreColumns(): void
    {
        if (! $this->headerRow) {
            throw new RuntimeException('This method is only available when using header rows.');
        }

        $this->allowMoreColumns = true;
    }

    /**
     * @throws RuntimeException If a header row is configured but the header row is empty.
     */
    public function getIterator(): Generator
    {
        // A BOM before an opening quote prevents fgetcsv() from recognizing the enclosure.
        if (stream_get_meta_data($this->handle)['seekable'] && ftell($this->handle) === 0) {
            if (fread($this->handle, 3) !== "\xEF\xBB\xBF" && fseek($this->handle, 0) !== 0) {
                throw new RuntimeException('Cannot rewind CSV stream after checking for a UTF-8 BOM.');
            }
        }

        $columnNames = [];
        $columnCount = 0;
        $startLine = 1;

        if ($this->headerRow) {
            $columnNames = $this->readRow();

            if ($columnNames === null) {
                throw new RuntimeException('Expected header row, found EOF.');
            }

            $this->checkColumnNames($columnNames);
            $columnCount = count($columnNames);

            if ($columnCount === 0) {
                throw new RuntimeException('Empty header line.');
            }

            $startLine = 2;
        }

        for ($line = $startLine; ; $line++) {
            $row = $this->readRow();

            if ($row === null) { // EOF
                return;
            }

            $rowColumnCount = count($row);

            if ($rowColumnCount === 0) {
                // skip empty lines
                continue;
            }

            if ($columnNames) {
                if ($rowColumnCount !== $columnCount) {
                    if ($rowColumnCount < $columnCount && $this->allowLessColumns) {
                        $row = array_pad($row, $columnCount, null);
                    } elseif ($rowColumnCount > $columnCount && $this->allowMoreColumns) {
                        $row = array_slice($row, 0, $columnCount);
                    } else {
                        throw new RuntimeException(sprintf(
                            'Expected %d columns on line %d, found %d.',
                            $columnCount,
                            $line,
                            $rowColumnCount,
                        ));
                    }
                }

                yield array_combine($columnNames, $row);
            } else {
                yield $row;
            }
        }
    }

    /**
     * Checks column names for empty names & duplicates.
     *
     * @param string[] $columnNames
     */
    private function checkColumnNames(array $columnNames): void
    {
        $processedNames = [];

        foreach ($columnNames as $key => $columnName) {
            $columnNumber = $key + 1;

            if (isset($processedNames[$columnName])) {
                throw new RuntimeException(sprintf(
                    'Duplicate column name "%s" at columns %d and %d.',
                    $columnName,
                    $processedNames[$columnName],
                    $columnNumber,
                ));
            }

            $processedNames[$columnName] = $columnNumber;
        }
    }

    /**
     * Reads one row from the CSV file.
     *
     * If EOF is reached, NULL is returned.
     * If the line is empty, an empty array is returned.
     *
     * @throws RuntimeException If the file handle is invalid.
     */
    private function readRow(): ?array
    {
        $row = @fgetcsv($this->handle, 0, $this->delimiter, $this->enclosure, $this->escape);

        // fgetcsv() returns NULL if an invalid handle is supplied...
        if ($row === null) {
            throw new RuntimeException('Invalid file handle.');
        }

        // ...or FALSE on other errors, including end of file.
        if ($row === false) {
            return null;
        }

        // A blank line in a CSV file will be returned as an array comprising a single null field,
        // and will not be treated as an error.
        if ($row[0] === null) {
            return [];
        }

        return $row;
    }
}
