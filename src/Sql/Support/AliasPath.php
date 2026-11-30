<?php

namespace FQL\Sql\Support;

use FQL\Exception\AliasException;

/**
 * A SELECT alias read as an output path.
 *
 * An unquoted dot in an alias nests the value in the result row, the same way the
 * path would read it back: `AS VARIANTS.VARIANT` yields
 * `['VARIANTS' => ['VARIANT' => …]]`. A trailing `[]` makes the value a list
 * (`AS VARIANTS.VARIANT[]`): a list stays as it is, `null` becomes `[]` and any
 * other value becomes a one-item list. The XML writer writes one `<VARIANT>`
 * element per item.
 *
 * Backticks keep a segment literal: `` AS `a.b` `` is the plain key `a.b`,
 * `` AS `a.b`.c `` nests `c` under the key `a.b`. An alias in single or double
 * quotes is always a plain key.
 */
final class AliasPath
{
    /**
     * @param non-empty-list<string> $segments
     */
    private function __construct(
        public readonly array $segments,
        public readonly bool $list
    ) {
    }

    /**
     * Reads an alias as an output path; null when it is a plain key (a single
     * segment without `[]`).
     *
     * @throws AliasException when the alias is not a valid output path
     */
    public static function parse(string $alias): ?self
    {
        if (strpbrk($alias, '.[]') === false || self::isStringQuoted($alias)) {
            return null;
        }

        $segments = [];
        $current = '';
        $hasCurrent = false;
        $afterQuote = false;
        $list = false;
        $length = strlen($alias);

        for ($i = 0; $i < $length; $i++) {
            $char = $alias[$i];
            if ($list) {
                throw self::invalid($alias, '[] is allowed only at the end');
            }

            if ($char === '`') {
                $end = strpos($alias, '`', $i + 1);
                if ($end === false) {
                    throw self::invalid($alias, 'unclosed backtick');
                }
                if ($hasCurrent) {
                    throw self::invalid($alias, 'a backticked part must be a whole segment');
                }
                $current = substr($alias, $i + 1, $end - $i - 1);
                if ($current === '') {
                    throw self::invalid($alias, 'empty segment');
                }
                $hasCurrent = true;
                $afterQuote = true;
                $i = $end;
                continue;
            }

            if ($char === '.') {
                if (!$hasCurrent) {
                    throw self::invalid($alias, 'empty segment');
                }
                $segments[] = $current;
                $current = '';
                $hasCurrent = false;
                $afterQuote = false;
                continue;
            }

            if ($char === '[') {
                if (($alias[$i + 1] ?? '') !== ']') {
                    throw self::invalid($alias, 'only [] is allowed');
                }
                if (!$hasCurrent) {
                    throw self::invalid($alias, '[] must follow a segment');
                }
                $list = true;
                $i++;
                continue;
            }

            if ($char === ']') {
                throw self::invalid($alias, 'only [] is allowed');
            }

            if ($afterQuote) {
                throw self::invalid($alias, 'a backticked part must be a whole segment');
            }
            $current .= $char;
            $hasCurrent = true;
        }

        if (!$hasCurrent) {
            throw self::invalid($alias, 'empty segment');
        }
        $segments[] = $current;

        if (count($segments) === 1 && !$list) {
            return null;
        }

        foreach ($segments as $segment) {
            if ($segment === '*') {
                throw self::invalid($alias, '* is not allowed');
            }
        }

        return new self($segments, $list);
    }

    /**
     * The output segments a SELECT key occupies: the path of an alias that is one,
     * otherwise the plain key as the result row names it.
     *
     * @return non-empty-list<string>
     * @throws AliasException
     */
    public static function segmentsOf(string $key, bool $isAlias): array
    {
        if ($isAlias) {
            $path = self::parse($key);
            if ($path !== null) {
                return $path->segments;
            }
        }

        return [self::isStringQuoted($key) ? substr($key, 1, -1) : str_replace('`', '', $key)];
    }

    /**
     * Whether two output places overlap: one path is the other or lies inside it
     * (`a` and `a.b`, `a.b` and `a.b`). Two plain keys never collide here; equal
     * plain keys are a duplicate field, reported by the caller.
     *
     * @param non-empty-list<string> $first
     * @param non-empty-list<string> $second
     */
    public static function collides(array $first, array $second): bool
    {
        if (count($first) === 1 && count($second) === 1) {
            return false;
        }
        $common = min(count($first), count($second));
        return array_slice($first, 0, $common) === array_slice($second, 0, $common);
    }

    /**
     * Strips the outer backticks of a quoted alias (`` `Kód` `` → `Kód`), except when
     * they are what keeps a dot or `[]` literal (`` `a.b` `` stays quoted, so it is
     * the plain key `a.b` and not the path `a` → `b`).
     */
    public static function unquote(string $alias): string
    {
        $length = strlen($alias);
        if ($length >= 2 && $alias[0] === '`' && $alias[$length - 1] === '`') {
            $inner = substr($alias, 1, -1);
            if (!str_contains($inner, '`') && strpbrk($inner, '.[]') === false) {
                return $inner;
            }
        }

        return $alias;
    }

    /**
     * Shapes a value for a path ending in `[]`: a list stays, `null` is an empty
     * list and anything else is wrapped in a one-item list.
     *
     * @return list<mixed>
     */
    public static function toList(mixed $value): array
    {
        if ($value === null) {
            return [];
        }
        if (is_array($value) && array_is_list($value)) {
            return $value;
        }

        return [$value];
    }

    private static function isStringQuoted(string $alias): bool
    {
        $length = strlen($alias);
        return $length >= 2
            && ($alias[0] === '"' || $alias[0] === "'")
            && $alias[$length - 1] === $alias[0];
    }

    private static function invalid(string $alias, string $reason): AliasException
    {
        return new AliasException(sprintf('Invalid alias "%s": %s', $alias, $reason));
    }
}
