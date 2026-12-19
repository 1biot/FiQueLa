<?php

namespace FQL\Sql\Builder;

use FQL\Sql\Ast\Expression\CteReferenceNode;
use FQL\Sql\Ast\Expression\ExpressionNode;
use FQL\Sql\Ast\Expression\SubQueryNode;
use FQL\Sql\Ast\Node\SelectStatementNode;

/**
 * Walks a {@see SelectStatementNode} and tallies how many times each CTE name is
 * referenced from FROM/JOIN sources (transitively via nested subqueries and UNION
 * branches). The result drives the stream-vs-replay decision in
 * {@see CteRegistry}.
 *
 * Nested CTE definitions themselves are also walked, so a reference in CTE B's
 * body to CTE A is counted for the purpose of deciding A's strategy.
 *
 * A statement nested inside (a UNION branch, a sub-query) that opens a WITH of
 * its own hides the names it defines: a reference to them there reads that CTE,
 * not the outer one of the same name, and is not counted for it.
 */
final class CteReferenceCounter
{
    /**
     * @return array<string, int>
     */
    public function count(SelectStatementNode $statement): array
    {
        $counts = [];
        $this->walkStatement($statement, $counts, [], true);
        return $counts;
    }

    /**
     * @param array<string, int> $counts
     * @param array<string, true> $hidden names a nested WITH defines again
     */
    private function walkStatement(SelectStatementNode $statement, array &$counts, array $hidden, bool $root): void
    {
        // Each CTE body sees only the names defined before it, so it is walked
        // before the names after it are hidden.
        foreach ($statement->commonTables as $cte) {
            $this->walkStatement($cte->query, $counts, $hidden, false);
            if (!$root) {
                $hidden[$cte->name] = true;
            }
        }

        if ($statement->from !== null) {
            $this->walkSource($statement->from->source, $counts, $hidden);
        }

        foreach ($statement->joins as $join) {
            $this->walkSource($join->source, $counts, $hidden);
        }

        foreach ($statement->unions as $union) {
            $this->walkStatement($union->query, $counts, $hidden, false);
        }
    }

    /**
     * @param array<string, int> $counts
     * @param array<string, true> $hidden
     */
    private function walkSource(ExpressionNode $source, array &$counts, array $hidden): void
    {
        if ($source instanceof CteReferenceNode) {
            if (!isset($hidden[$source->name])) {
                $counts[$source->name] = ($counts[$source->name] ?? 0) + 1;
            }
            return;
        }
        if ($source instanceof SubQueryNode) {
            $this->walkStatement($source->query, $counts, $hidden, false);
        }
    }
}
