<?php

namespace FQL\Stream\Writers;

use FQL\Exception\InvalidArgumentException;
use FQL\Exception\UnableOpenFileException;
use FQL\Exception\UnexpectedValueException;
use FQL\Interface\Writer;
use FQL\Query\FileQuery;

/**
 * Writes rows as XML elements, the reverse of how {@see \FQL\Stream\XmlProvider}
 * reads them:
 *
 * - an associative array is an element with child elements;
 * - a list repeats its element once per item (`['VARIANT' => [a, b]]` is
 *   `<VARIANT>a</VARIANT><VARIANT>b</VARIANT>`); an empty list writes nothing;
 * - `@attributes` (an associative array) holds the element's attributes;
 * - `value` is the element's text when it sits only next to `@attributes`;
 * - a scalar is text, `null` an empty element.
 *
 * The row's columns are always named elements, also when their keys are 0, 1, …
 * (a CSV read with `useHeader: "0"`); a list is a list only inside a column.
 *
 * Names that are not valid XML names are rewritten: every character that may not
 * appear in a name (space, `:`, `/`, …) becomes `_` (diacritics stay), and `field_`
 * is prepended when the name does not start with a letter or `_`, so the column `0`
 * is `<field_0>`. Use aliases for exact names. Two keys of one element that would get
 * the same name (`0` and `field_0`, `a b` and `a_b`) would read back as one field, so
 * such a row throws {@see InvalidArgumentException} before any of it is written; so do
 * two attributes of one element.
 *
 * Text and attribute values must be valid UTF-8 made of characters XML 1.0 can hold
 * (not the control characters below U+0020 other than tab, line feed and carriage
 * return, nor U+FFFE and U+FFFF); otherwise the file would not be XML a parser reads.
 * Such a row throws {@see UnexpectedValueException} before any of it is written, as
 * does an object whose value cannot be written as JSON. Each value is turned into
 * text once, for the check, and that text is what is written (a `Stringable` is
 * called once).
 *
 * The XML is written to the file with `fwrite()` as the rows come, as bytes (UTF-16
 * too), in parts of about 64 KB and the rest on {@see close()}. A part not written
 * whole, as on a full disk, throws {@see UnableOpenFileException}, and so does every
 * later write and the close (the file is incomplete); {@see close()} closes the file
 * either way.
 */
class XmlWriter implements Writer
{
    private const ATTRIBUTES_KEY = '@attributes';
    private const VALUE_KEY = 'value';
    private const LIST_ITEM_ELEMENT = 'item';

    /** XML 1.0 NameStartChar without `:` (regex character-class body, /u). */
    private const NAME_START_CHAR = 'A-Z_a-z\x{C0}-\x{D6}\x{D8}-\x{F6}\x{F8}-\x{2FF}\x{370}-\x{37D}'
        . '\x{37F}-\x{1FFF}\x{200C}-\x{200D}\x{2070}-\x{218F}\x{2C00}-\x{2FEF}\x{3001}-\x{D7FF}'
        . '\x{F900}-\x{FDCF}\x{FDF0}-\x{FFFD}\x{10000}-\x{EFFFF}';

    /** XML 1.0 NameChar without `:` (regex character-class body, /u). */
    private const NAME_CHAR = self::NAME_START_CHAR . '\-.0-9\x{B7}\x{300}-\x{36F}\x{203F}-\x{2040}';

    /** A character XML 1.0 cannot hold (the complement of Char, /u). */
    private const NOT_XML_CHAR = '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u';

    private \XMLWriter $writer;

    /** Bytes of XML collected before they are written to the file. */
    private const WRITE_SIZE = 65536;

    /** @var resource|null the file, until {@see close()} */
    private $handle;

    /** The {@see XmlOutputStream} buffer `\XMLWriter` writes to. */
    private string $output = '';

    /** XML built and not written to the file yet. */
    private string $pending = '';

    /** Why an earlier write failed; every later write fails too. */
    private ?string $failure = null;

    private int $rows = 0;
    private string $rootElement;
    private string $rowElement;

    /** @var array<string, string> key => its XML name, for the keys seen so far */
    private array $names = [];

    /**
     * @throws UnableOpenFileException when the file cannot be opened
     */
    public function __construct(private readonly FileQuery $fileQuery)
    {
        $file = $this->fileQuery->file ?? 'php://memory';
        $handle = @fopen($file, 'wb');
        if ($handle === false) {
            throw new UnableOpenFileException(sprintf('Unable to open XML target "%s" for writing.', $file));
        }
        $this->handle = $handle;

        // \XMLWriter writes the XML, as bytes, to a stream that only collects it, and
        // this class writes it to the file: it can tell when a write fails, which
        // \XMLWriter writing to the file cannot. Not \XMLWriter::outputMemory(): before
        // PHP 8.5 it cuts the XML at the first zero byte (UTF-16).
        [$this->output, $uri] = XmlOutputStream::open();
        $this->writer = new \XMLWriter();
        if (!$this->writer->openUri($uri)) {
            XmlOutputStream::release($this->output);
            fclose($handle);
            throw new UnableOpenFileException(sprintf('Unable to start the XML for "%s".', $file));
        }
        $this->writer->setIndent(true);

        $encoding = (string) $this->fileQuery->getParam('encoding', 'utf-8');
        $this->writer->startDocument('1.0', $encoding);

        [$this->rootElement, $this->rowElement] = $this->resolveElements($this->fileQuery->query);
        $this->writer->startElement($this->rootElement);
    }

    /**
     * @param array<int|string, mixed> $row
     * @throws InvalidArgumentException when two keys of one element get the same XML name
     * @throws UnexpectedValueException when a value is not text XML can hold
     * @throws UnableOpenFileException when the XML is not written to the file whole
     */
    public function write(array $row): void
    {
        if ($this->handle === null) {
            throw new UnableOpenFileException(sprintf('Cannot write XML to "%s": the writer is closed.', $this->file()));
        }
        if ($this->failure !== null) {
            throw new UnableOpenFileException($this->failure);
        }
        $this->rows++;
        // The whole row is checked first; what is written is the text that was checked.
        $this->writeElement($this->rowElement, $this->prepare($row, $this->rowElement, true), true);
        $this->pending .= $this->output();
        if (strlen($this->pending) >= self::WRITE_SIZE) {
            $this->writePending(sprintf('at row %d', $this->rows));
        }
    }

    /**
     * Ends the document and closes the file; the file is closed also when the end of
     * the document cannot be written. A second call does nothing.
     *
     * @throws UnableOpenFileException when the end of the document is not written whole
     */
    public function close(): void
    {
        $handle = $this->handle;
        if ($handle === null) {
            return;
        }
        try {
            $this->writer->endElement();
            $this->writer->endDocument();
            $this->pending .= $this->output();
            $this->writePending('at the end of the document');
        } finally {
            fclose($handle);
            $this->handle = null;
            XmlOutputStream::release($this->output);
        }
    }

    public function __destruct()
    {
        XmlOutputStream::release($this->output);
    }

    public function getFileQuery(): FileQuery
    {
        return $this->fileQuery->query === null
            ? $this->fileQuery->withQuery($this->rootElement . '.' . $this->rowElement)
            : $this->fileQuery;
    }

    /**
     * The XML `\XMLWriter` built since the last call, as bytes.
     */
    private function output(): string
    {
        $this->writer->flush();
        return XmlOutputStream::take($this->output);
    }

    /**
     * Writes the XML collected so far to the file, whole, or throws.
     *
     * @param string $where where in the document the XML ends, for the message
     * @throws UnableOpenFileException
     */
    private function writePending(string $where): void
    {
        if ($this->failure !== null) {
            throw new UnableOpenFileException($this->failure);
        }
        $xml = $this->pending;
        $this->pending = '';
        if ($xml !== '' && $this->handle !== null && @fwrite($this->handle, $xml) !== strlen($xml)) {
            $this->failure = sprintf('Failed to write XML to "%s" %s; the file is incomplete.', $this->file(), $where);
            throw new UnableOpenFileException($this->failure);
        }
    }

    private function file(): string
    {
        return $this->fileQuery->file ?? 'php://memory';
    }

    /**
     * Writes `$value` under `$name`: once, or once per item of a list.
     *
     * @param string|array<int|string, mixed> $value
     */
    private function writeNamed(string $name, string|array $value): void
    {
        if (is_array($value) && array_is_list($value)) {
            foreach ($value as $item) {
                /** @var string|array<int|string, mixed> $item */
                $this->writeElement($name, $item);
            }
            return;
        }

        $this->writeElement($name, $value);
    }

    /**
     * Writes a value {@see prepare()} gave: every text and attribute value is text.
     *
     * @param string|array<int|string, mixed> $value
     * @param bool $row the value is a row: its keys are column names, even 0, 1, …
     */
    private function writeElement(string $name, string|array $value, bool $row = false): void
    {
        $this->writer->startElement($this->sanitizeElementName($name));

        if (!is_array($value)) {
            $this->writer->text($value);
            $this->writer->endElement();
            return;
        }

        if (!$row && array_is_list($value)) {
            // A list directly inside a list has no name of its own.
            foreach ($value as $item) {
                /** @var string|array<int|string, mixed> $item */
                $this->writeElement(self::LIST_ITEM_ELEMENT, $item);
            }
            $this->writer->endElement();
            return;
        }

        $attributes = $value[self::ATTRIBUTES_KEY] ?? null;
        if (is_array($attributes) && $attributes !== [] && !array_is_list($attributes)) {
            foreach ($attributes as $attribute => $attributeValue) {
                /** @var string $attributeValue */
                $this->writer->writeAttribute($this->sanitizeElementName((string) $attribute), $attributeValue);
            }
            unset($value[self::ATTRIBUTES_KEY]);

            if (array_keys($value) === [self::VALUE_KEY] && !is_array($value[self::VALUE_KEY])) {
                /** @var string $text */
                $text = $value[self::VALUE_KEY];
                $this->writer->text($text);
                $this->writer->endElement();
                return;
            }
        }

        foreach ($value as $childName => $childValue) {
            /** @var string|array<int|string, mixed> $childValue */
            $this->writeNamed((string) $childName, $childValue);
        }
        $this->writer->endElement();
    }

    /**
     * Walks `$value` as {@see writeElement()} writes it, throws when it cannot be
     * written as XML that reads back as it is (two keys of one element under the same
     * name, a value that is not text XML can hold), and returns it with every text and
     * attribute value replaced by its text, in new arrays (the input is only read):
     * each value is turned into text once, and the text that was checked is the text
     * written.
     *
     * @param array<int|string, mixed> $value
     * @param string $name the XML name of the element `$value` is written in
     * @param bool $row the value is a row: its keys are column names, even 0, 1, …
     * @return array<int|string, mixed> the same keys and nesting, every leaf a string
     * @throws InvalidArgumentException
     * @throws UnexpectedValueException
     */
    private function prepare(array $value, string $name, bool $row): array
    {
        if (!$row && array_is_list($value)) {
            // `<item>` elements, one per item.
            return $this->prepareItems($value, self::LIST_ITEM_ELEMENT);
        }

        // The prepared row and its attributes are new arrays, never the input: a value of
        // the input may be a reference to a variable of the caller, and assigning to the
        // input would change that variable.
        $prepared = [];
        $children = $value;
        $attributes = $value[self::ATTRIBUTES_KEY] ?? null;
        if (is_array($attributes) && $attributes !== [] && !array_is_list($attributes)) {
            $this->assertDistinctKeys($attributes, 'the attribute %s');
            $preparedAttributes = [];
            foreach ($attributes as $attribute => $attributeValue) {
                $preparedAttributes[$attribute] = $this->text(
                    $attributeValue,
                    $name,
                    $this->sanitizeElementName((string) $attribute)
                );
            }
            $prepared[self::ATTRIBUTES_KEY] = $preparedAttributes;
            unset($children[self::ATTRIBUTES_KEY]);
            if (array_keys($children) === [self::VALUE_KEY] && !is_array($children[self::VALUE_KEY])) {
                $prepared[self::VALUE_KEY] = $this->text($children[self::VALUE_KEY], $name);
                return $prepared;
            }
        }

        $this->assertDistinctKeys($children, '<%s>');
        foreach ($children as $key => $child) {
            $childName = $this->sanitizeElementName((string) $key);
            // A list repeats one element per item.
            $prepared[$key] = is_array($child) && array_is_list($child)
                ? $this->prepareItems($child, $childName)
                : $this->prepareElement($child, $childName);
        }
        return $prepared;
    }

    /**
     * @param list<mixed> $items
     * @return list<string|array<int|string, mixed>>
     */
    private function prepareItems(array $items, string $name): array
    {
        $prepared = [];
        foreach ($items as $item) {
            $prepared[] = $this->prepareElement($item, $name);
        }
        return $prepared;
    }

    /**
     * @return string|array<int|string, mixed>
     */
    private function prepareElement(mixed $value, string $name): string|array
    {
        return is_array($value) ? $this->prepare($value, $name, false) : $this->text($value, $name);
    }

    /**
     * The text a value is written as, checked: a scalar as text, `null` empty, an
     * object as its string or as JSON.
     *
     * @param string $element the XML name of the element the value is written in
     * @param string|null $attribute the XML name of the attribute, for an attribute value
     * @throws UnexpectedValueException when the text is not valid UTF-8, holds a
     *     character XML 1.0 cannot hold, or the object cannot be written as JSON
     */
    private function text(mixed $value, string $element, ?string $attribute = null): string
    {
        $place = $attribute === null
            ? sprintf('the text of <%s>', $element)
            : sprintf('the attribute %s of <%s>', $attribute, $element);
        $text = $this->scalarText($value);
        if ($text === null) {
            throw new UnexpectedValueException(sprintf(
                'Cannot write XML: %s cannot be written as JSON: %s',
                $attribute === null ? sprintf('the value of <%s>', $element) : $place,
                json_last_error_msg()
            ));
        }

        $found = preg_match(self::NOT_XML_CHAR, $text, $match);
        if ($found === false) {
            throw new UnexpectedValueException(sprintf(
                'Cannot write XML: %s is not valid UTF-8; read the source with its encoding',
                $place
            ));
        }
        if ($found === 1) {
            throw new UnexpectedValueException(sprintf(
                'Cannot write XML: %s holds U+%04X, a character XML 1.0 cannot hold',
                $place,
                mb_ord($match[0], 'UTF-8')
            ));
        }
        return $text;
    }

    /**
     * @param array<int|string, mixed> $values
     * @param string $place how the name is written, `%s` for the name
     * @throws InvalidArgumentException
     */
    private function assertDistinctKeys(array $values, string $place): void
    {
        $seen = [];
        foreach (array_keys($values) as $key) {
            $key = (string) $key;
            $name = $this->sanitizeElementName($key);
            if (isset($seen[$name])) {
                throw new InvalidArgumentException(sprintf(
                    'Cannot write XML: the keys "%s" and "%s" are both written as %s, and reading the file '
                        . 'back would merge them into one field; give one of them a different alias',
                    $seen[$name],
                    $key,
                    sprintf($place, $name)
                ));
            }
            $seen[$name] = $key;
        }
    }

    /**
     * The text of a value: a scalar as text, `null` empty, an object as its string or
     * as JSON; `null` when it cannot be written as JSON. Called once per value, by
     * {@see text()}.
     */
    private function scalarText(mixed $value): ?string
    {
        if (is_scalar($value) || $value === null) {
            return (string) ($value ?? '');
        }
        if ($value instanceof \Stringable) {
            return (string) $value;
        }

        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $encoded === false ? null : $encoded;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolveElements(?string $query): array
    {
        if ($query === null || $query === '') {
            return ['rows', 'row'];
        }

        $parts = array_values(array_filter(explode('.', $query), static fn (string $part) => $part !== ''));
        $root = $parts[0] ?? 'rows';
        $row = $parts[1] ?? 'row';

        return [$this->sanitizeElementName($root), $this->sanitizeElementName($row)];
    }

    /**
     * A valid XML name (XML 1.0, fifth edition) without a namespace prefix: any other
     * character becomes `_`, and `field_` is prepended when the name does not start
     * with a name-start character. The colon is replaced too, since the writer
     * declares no namespaces.
     */
    private function sanitizeElementName(string $name): string
    {
        if (isset($this->names[$name])) {
            return $this->names[$name];
        }

        $sanitized = preg_replace('/[^' . self::NAME_CHAR . ']/u', '_', $name)
            // Not valid UTF-8: fall back to ASCII, byte by byte.
            ?? preg_replace('/[^A-Za-z0-9_.\-]/', '_', $name)
            ?? '';

        if ($sanitized === '' || preg_match('/^[' . self::NAME_START_CHAR . ']/u', $sanitized) !== 1) {
            $sanitized = 'field_' . $sanitized;
        }

        // Every row repeats the same keys; bounded for keys that never repeat.
        if (count($this->names) < 1024) {
            $this->names[$name] = $sanitized;
        }
        return $sanitized;
    }
}
