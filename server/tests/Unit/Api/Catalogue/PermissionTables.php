<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Catalogue;

/**
 * The permission tables of every area together, one table for each area so that two changes to keys of
 * different areas never edit one file. An area with no key yet has its table, empty.
 */
final class PermissionTables
{
    /**
     * Every key of every table, each with its area.
     *
     * @return array<string, array{area: string, level: string, relationships: list<string>, personOnly: bool, readsPersonalData: bool, heldInGoodStanding: bool, mayBeLimitedTo: list<string>}>
     */
    public static function all(): array
    {
        $tables = [
            MembersPermissions::AREA => MembersPermissions::ROWS,
            MoneyPermissions::AREA => MoneyPermissions::ROWS,
            EventsPermissions::AREA => EventsPermissions::ROWS,
            CertificationsPermissions::AREA => CertificationsPermissions::ROWS,
            AccessPermissions::AREA => AccessPermissions::ROWS,
            MessagesPermissions::AREA => MessagesPermissions::ROWS,
            ReportsPermissions::AREA => ReportsPermissions::ROWS,
            SystemPermissions::AREA => SystemPermissions::ROWS,
        ];
        $all = [];
        foreach ($tables as $area => $rows) {
            foreach ($rows as $key => $row) {
                if (isset($all[$key])) {
                    throw new \LogicException("{$key} has a row in the tables of {$all[$key]['area']} and of {$area}.");
                }
                $all[$key] = ['area' => $area] + $row;
            }
        }

        return $all;
    }
}
