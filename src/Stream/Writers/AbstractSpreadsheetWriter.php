<?php

namespace FQL\Stream\Writers;

use FQL\Exception\UnableOpenFileException;
use FQL\Exception\UnexpectedValueException;
use FQL\Interface\Writer;
use FQL\Query\FileQuery;
use FQL\Utils\FileQueryPathValidator;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\ODS\Writer as OdsFileWriter;
use OpenSpout\Writer\XLSX\Writer as XlsxFileWriter;

/**
 * The header has the columns of every row, in the order they first appear, so the rows are
 * kept aside ({@see RowSpool}) and given to OpenSpout on {@see close()}. Text is written as
 * text: a value starting with `=` is not a formula.
 */
abstract class AbstractSpreadsheetWriter implements Writer
{
    protected XlsxFileWriter|OdsFileWriter $writer;

    private readonly RowSpool $spool;
    private bool $initialized = false;
    private string $sheetName;
    private int $startColumnIndex;
    private int $startRow;
    private int $rows = 0;

    public function __construct(protected readonly FileQuery $fileQuery)
    {
        [$this->sheetName, $startCell] = $this->parseQuery($this->fileQuery->query);
        [$this->startColumnIndex, $this->startRow] = $this->parseCellReference($startCell);

        $this->spool = new RowSpool();
        $this->writer = $this->createWriter();
        $this->writer->openToFile($this->fileQuery->file ?? 'php://memory');

        if ($this->sheetName !== '') {
            $this->writer->getCurrentSheet()->setName($this->sheetName);
        }
    }

    /**
     * @param array<int|string, mixed> $row
     * @throws UnexpectedValueException when a text is not valid UTF-8 or a nested value
     *     cannot be written as JSON (OpenSpout would write an empty cell or a boolean)
     */
    public function write(array $row): void
    {
        $this->rows++;
        $this->spool->add($row, function (mixed $value, string $header, bool $new): string|int|float|bool|null {
            if ($new && !mb_check_encoding($header, 'UTF-8')) {
                throw new UnexpectedValueException(sprintf(
                    'Cannot write row %d to the spreadsheet: the column name "%s" is not valid UTF-8; '
                        . 'read the source with its encoding',
                    $this->rows,
                    mb_convert_encoding($header, 'UTF-8', 'UTF-8')
                ));
            }
            return $this->cellValue($value, $header);
        });
    }

    /**
     * @throws UnexpectedValueException
     */
    private function cellValue(mixed $value, string $header): string|int|float|bool|null
    {
        if (!is_scalar($value) && $value !== null) {
            $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($value === false) {
                throw new UnexpectedValueException(sprintf(
                    'Cannot write row %d to the spreadsheet: the value of "%s" cannot be written as JSON: %s',
                    $this->rows,
                    $header,
                    json_last_error_msg()
                ));
            }
        }
        if (is_string($value) && !mb_check_encoding($value, 'UTF-8')) {
            throw new UnexpectedValueException(sprintf(
                'Cannot write row %d to the spreadsheet: the value of "%s" is not valid UTF-8; '
                    . 'read the source with its encoding',
                $this->rows,
                $header
            ));
        }
        return $value;
    }

    /**
     * @throws UnableOpenFileException when the file is not a whole spreadsheet
     */
    public function close(): void
    {
        if (!$this->initialized) {
            $this->initializeStartPosition();
            $this->initialized = true;
            try {
                if ($this->spool->count() > 0) {
                    $headerStyle = new Style();
                    $this->writer->addRow($this->buildRow($this->spool->headers(), $headerStyle->setFontBold()));
                }
                foreach ($this->spool->rows() as $cells) {
                    $this->writer->addRow($this->buildRow($cells));
                }
            } finally {
                $this->spool->close();
            }
        }

        $this->writer->close();
        $this->assertWrittenWhole();
    }

    public function getFileQuery(): FileQuery
    {
        if ($this->fileQuery->query !== null) {
            return $this->fileQuery;
        }

        $query = $this->sheetName !== '' ? $this->sheetName : null;
        return $query !== null ? $this->fileQuery->withQuery($query) : $this->fileQuery;
    }

    abstract protected function createWriter(): XlsxFileWriter|OdsFileWriter;

    /**
     * OpenSpout builds the spreadsheet (a ZIP archive) aside and copies it into the file
     * on close without checking the copy: on a full disk the file is left empty or cut
     * short, without an error. The file must open as a consistent ZIP archive. A stream
     * (`php://output`) cannot be read back: it is not checked.
     *
     * @throws UnableOpenFileException
     */
    private function assertWrittenWhole(): void
    {
        $file = $this->fileQuery->file === null ? null : FileQueryPathValidator::localPath($this->fileQuery->file);
        if ($file === null) {
            return;
        }
        clearstatcache(true, $file);
        $zip = new \ZipArchive();
        // An empty file would open as an empty archive.
        $opened = (int) @filesize($file) > 0 ? $zip->open($file, \ZipArchive::CHECKCONS) : false;
        if ($opened !== true) {
            throw new UnableOpenFileException(
                sprintf('Failed to write the spreadsheet to "%s"; the file is incomplete.', $file)
            );
        }
        $zip->close();
    }

    /**
     * @param array<int, mixed> $values
     */
    private function buildRow(array $values, ?Style $style = null): Row
    {
        $cells = [];
        for ($i = 0; $i < $this->startColumnIndex; $i++) {
            $cells[] = Cell::fromValue('');
        }

        foreach ($values as $value) {
            // Cell::fromValue() makes a formula of text that starts with "=".
            $cells[] = is_string($value) ? new StringCell($value, null) : Cell::fromValue($value);
        }

        return new Row($cells, $style);
    }

    private function initializeStartPosition(): void
    {
        for ($row = 1; $row < $this->startRow; $row++) {
            $emptyRow = [];
            for ($column = 0; $column <= $this->startColumnIndex; $column++) {
                $emptyRow[] = Cell::fromValue('');
            }
            $this->writer->addRow(new Row($emptyRow));
        }
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function parseQuery(?string $query): array
    {
        if ($query === null || $query === '' || $query === '*') {
            return ['', 'A1'];
        }

        $parts = array_values(array_filter(explode('.', $query), static fn (string $part) => $part !== ''));
        $sheet = $parts[0] ?? '';
        $cell = isset($parts[1]) && $this->isCellReference($parts[1]) ? strtoupper($parts[1]) : 'A1';

        if ($sheet !== '' && $this->isCellReference($sheet) && !isset($parts[1])) {
            return ['', strtoupper($sheet)];
        }

        return [$sheet, $cell];
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function parseCellReference(string $cell): array
    {
        if (!preg_match('/^([A-Z]+)(\d+)$/', strtoupper($cell), $matches)) {
            return [0, 1];
        }

        $columnLetters = $matches[1];
        $row = (int) $matches[2];
        $columnIndex = 0;

        for ($i = 0, $len = strlen($columnLetters); $i < $len; $i++) {
            $columnIndex = $columnIndex * 26 + (ord($columnLetters[$i]) - ord('A') + 1);
        }

        return [$columnIndex - 1, $row];
    }

    private function isCellReference(string $value): bool
    {
        return (bool) preg_match('/^[A-Z]+\d+$/i', $value);
    }
}
