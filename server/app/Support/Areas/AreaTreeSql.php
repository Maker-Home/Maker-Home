<?php

declare(strict_types=1);

namespace App\Support\Areas;

/**
 * The tree of areas as SQL (docs/design.md D285, ACC-12, P6): what a list asks of an area's chain, worked
 * out in the statement that lists, so a page costs one statement however deep its areas sit. Nothing is
 * copied down the tree.
 */
final class AreaTreeSql
{
    /**
     * True where the area a column names, or an area above it, is marked out of service; false where none
     * is, or the column is null.
     *
     * @param  literal-string  $areaColumn  The column, qualified, such as `areas.id` or `tools.area_id`. Written by the code, never sent.
     * @return literal-string
     */
    public static function markedFrom(string $areaColumn): string
    {
        return "EXISTS (WITH RECURSIVE chain(id, parent_id, marked) AS (SELECT c.id, c.parent_id, c.out_of_service_since IS NOT NULL FROM areas c WHERE c.id = {$areaColumn} UNION SELECT p.id, p.parent_id, p.out_of_service_since IS NOT NULL FROM areas p JOIN chain ON p.id = chain.parent_id) SELECT 1 FROM chain WHERE chain.marked)";
    }

    /**
     * True where the area one column names is in the chain of the area another names: that area itself or an
     * area it sits inside; false where it is not, or either is null.
     *
     * @param  literal-string  $areaColumn  The column of the area asked about, qualified. Written by the code, never sent.
     * @param  literal-string  $chainOf  The column, or a statement giving one row key, of the area whose chain is asked. Written by the code, never sent.
     * @return literal-string
     */
    public static function inChainOf(string $areaColumn, string $chainOf): string
    {
        return "{$areaColumn} IN (WITH RECURSIVE chain(id, parent_id) AS (SELECT c.id, c.parent_id FROM areas c WHERE c.id = {$chainOf} UNION SELECT p.id, p.parent_id FROM areas p JOIN chain ON p.id = chain.parent_id) SELECT chain.id FROM chain)";
    }

    /**
     * The row keys of some areas and of every area inside them, as a statement of its own.
     *
     * @param  int  $count  How many public ids it is bound with, at least one.
     */
    public static function insideByPublicIds(int $count): string
    {
        $marks = implode(', ', array_fill(0, $count, '?'));

        return "WITH RECURSIVE inside(id) AS (SELECT id FROM areas WHERE public_id IN ({$marks}) UNION SELECT a.id FROM areas a JOIN inside ON a.parent_id = inside.id) SELECT id FROM inside";
    }

    /**
     * How many levels an area and the areas inside it take, itself counted as one: 1 for an area with none
     * inside it. Bound with the area's row key.
     */
    public static function levelsBelow(): string
    {
        return 'WITH RECURSIVE down(id, level) AS (SELECT id, 1 FROM areas WHERE id = ? UNION SELECT a.id, down.level + 1 FROM areas a JOIN down ON a.parent_id = down.id WHERE down.level < 8) SELECT max(level) AS levels FROM down';
    }
}
