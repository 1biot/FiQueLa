<?php

namespace FQL\Utils;

/**
 * Column names of a header row, made unique so no column of a row overwrites another.
 *
 * A CSV, XLSX or ODS header may repeat a name (`id,name,name`) – common in spreadsheet exports.
 * The rows are keyed by the header, so the second `name` used to overwrite the first and its
 * values were lost without an error.
 */
final class HeaderNames
{
    /**
     * The first occurrence of a name keeps it; each later one gets the lowest free suffix
     * `_2`, `_3`, … – free among every name of the header, so `a,a,a_2` becomes
     * `a, a_3, a_2` and a name written in the file is never renamed.
     *
     * @param list<string> $names
     * @return list<string>
     */
    public static function unique(array $names): array
    {
        $taken = array_fill_keys($names, true);
        if (count($taken) === count($names)) {
            return $names;
        }

        $seen = [];
        foreach ($names as $i => $name) {
            if (!isset($seen[$name])) {
                $seen[$name] = true;
                continue;
            }
            $n = 2;
            while (isset($taken["{$name}_{$n}"])) {
                $n++;
            }
            $names[$i] = "{$name}_{$n}";
            $taken[$names[$i]] = true;
        }

        return $names;
    }
}
