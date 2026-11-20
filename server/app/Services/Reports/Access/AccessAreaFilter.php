<?php

declare(strict_types=1);

namespace App\Services\Reports\Access;

use App\Enums\Catalogue\Permission;
use App\Support\Reports\ReportParameter;

/**
 * The one filter by area of the reports of the access record (docs/design.md REP-3, ACC-13, D285): the
 * checks made at an area, at an area inside it, or at a tool of either, with the tree read as it stands
 * now. A check keeps where its hardware was located then, a tool or an area, and the tool's area is read
 * now. It is worked out inside the report's own statement, so it costs no statement of its own however
 * deep the area sits, and an area not on file keeps every check out.
 */
final class AccessAreaFilter
{
    /** The parameter's name. */
    public const string NAME = 'areaId';

    /**
     * The parameter, named and asked as the access record's list asks it.
     */
    public static function parameter(): ReportParameter
    {
        return new ReportParameter(self::NAME, 'Only the checks made at this area, at an area inside it, or at a tool of either, by its id.', asks: Permission::AccessAreaView);
    }

    /**
     * The start of a statement that filters by an area: the areas inside it, itself among them, bound
     * with the area's public id.
     *
     * @return literal-string
     */
    public static function inside(): string
    {
        return 'WITH RECURSIVE inside(id) AS (SELECT id FROM areas WHERE public_id = ? UNION SELECT a.id FROM areas a JOIN inside ON a.parent_id = inside.id) ';
    }

    /**
     * What keeps a check of `access_records` to those areas, with `tools` joined on its tool.
     *
     * @return literal-string
     */
    public static function within(): string
    {
        return ' AND coalesce(tools.area_id, access_records.area_id) IN (SELECT id FROM inside)';
    }
}
