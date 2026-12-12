<?php

namespace FQL\Stream\Writers;

use FQL\Exception\InvalidArgumentException;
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

    private \XMLWriter $writer;
    private string $rootElement;
    private string $rowElement;

    /** @var array<string, string> key => its XML name, for the keys seen so far */
    private array $names = [];

    public function __construct(private readonly FileQuery $fileQuery)
    {
        $this->writer = new \XMLWriter();
        $this->writer->openUri($this->fileQuery->file ?? 'php://memory');
        $this->writer->setIndent(true);

        $encoding = (string) $this->fileQuery->getParam('encoding', 'utf-8');
        $this->writer->startDocument('1.0', $encoding);

        [$this->rootElement, $this->rowElement] = $this->resolveElements($this->fileQuery->query);
        $this->writer->startElement($this->rootElement);
    }

    /**
     * @param array<int|string, mixed> $row
     */
    public function write(array $row): void
    {
        $this->assertDistinctNames($row, true);
        $this->writeElement($this->rowElement, $row, true);
    }

    public function close(): void
    {
        $this->writer->endElement();
        $this->writer->endDocument();
        $this->writer->flush();
    }

    public function getFileQuery(): FileQuery
    {
        return $this->fileQuery->query === null
            ? $this->fileQuery->withQuery($this->rootElement . '.' . $this->rowElement)
            : $this->fileQuery;
    }

    /**
     * Writes `$value` under `$name`: once, or once per item of a list.
     */
    private function writeNamed(string $name, mixed $value): void
    {
        if (is_array($value) && array_is_list($value)) {
            foreach ($value as $item) {
                $this->writeElement($name, $item);
            }
            return;
        }

        $this->writeElement($name, $value);
    }

    /**
     * @param bool $row the value is a row: its keys are column names, even 0, 1, …
     */
    private function writeElement(string $name, mixed $value, bool $row = false): void
    {
        $this->writer->startElement($this->sanitizeElementName($name));

        if (!is_array($value)) {
            $this->writeText($value);
            $this->writer->endElement();
            return;
        }

        if (!$row && array_is_list($value)) {
            // A list directly inside a list has no name of its own.
            foreach ($value as $item) {
                $this->writeElement(self::LIST_ITEM_ELEMENT, $item);
            }
            $this->writer->endElement();
            return;
        }

        $attributes = $value[self::ATTRIBUTES_KEY] ?? null;
        if (is_array($attributes) && $attributes !== [] && !array_is_list($attributes)) {
            foreach ($attributes as $attribute => $attributeValue) {
                $this->writer->writeAttribute(
                    $this->sanitizeElementName((string) $attribute),
                    $this->scalarText($attributeValue)
                );
            }
            unset($value[self::ATTRIBUTES_KEY]);

            if (array_keys($value) === [self::VALUE_KEY] && !is_array($value[self::VALUE_KEY])) {
                $this->writeText($value[self::VALUE_KEY]);
                $this->writer->endElement();
                return;
            }
        }

        foreach ($value as $childName => $childValue) {
            $this->writeNamed((string) $childName, $childValue);
        }
        $this->writer->endElement();
    }

    /**
     * Walks `$value` as {@see writeElement()} writes it and throws when two keys of one
     * element are written under the same name.
     *
     * @param array<int|string, mixed> $value
     * @param bool $row the value is a row: its keys are column names, even 0, 1, …
     * @throws InvalidArgumentException
     */
    private function assertDistinctNames(array $value, bool $row): void
    {
        if (!$row && array_is_list($value)) {
            // `<item>` elements, one per item.
            $this->assertDistinctNamesInside($value);
            return;
        }

        $attributes = $value[self::ATTRIBUTES_KEY] ?? null;
        if (is_array($attributes) && $attributes !== [] && !array_is_list($attributes)) {
            $this->assertDistinctKeys($attributes, 'the attribute %s');
            unset($value[self::ATTRIBUTES_KEY]);
            if (array_keys($value) === [self::VALUE_KEY] && !is_array($value[self::VALUE_KEY])) {
                return;
            }
        }

        $this->assertDistinctKeys($value, '<%s>');
        foreach ($value as $child) {
            if (is_array($child)) {
                // A list repeats one element per item.
                array_is_list($child) ? $this->assertDistinctNamesInside($child) : $this->assertDistinctNames($child, false);
            }
        }
    }

    /**
     * @param list<mixed> $items
     */
    private function assertDistinctNamesInside(array $items): void
    {
        foreach ($items as $item) {
            if (is_array($item)) {
                $this->assertDistinctNames($item, false);
            }
        }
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

    private function writeText(mixed $value): void
    {
        $this->writer->text($this->scalarText($value));
    }

    private function scalarText(mixed $value): string
    {
        if (is_scalar($value) || $value === null) {
            return (string) ($value ?? '');
        }
        if ($value instanceof \Stringable) {
            return (string) $value;
        }

        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $encoded === false ? '' : $encoded;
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
