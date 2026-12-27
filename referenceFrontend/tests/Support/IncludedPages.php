<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * A scripted record whose lists are includes of its read (API-25): each list the test gives under its include's
 * name is moved under `included`, as the first and only page of its list, and named in `includable`, as the server
 * answers a read that named it.
 */
final class IncludedPages
{
    /**
     * The record with each of these lists given as the include of its name.
     *
     * @param  array<string, mixed>  $record  The record as scripted, a list under an include's name among its fields.
     * @param  list<string>  $names  The names of its includes that are lists.
     * @return array<string, mixed>
     */
    public static function fold(array $record, array $names): array
    {
        $included = is_array($record['included'] ?? null) ? $record['included'] : [];
        $includable = is_array($record['includable'] ?? null) ? $record['includable'] : [];
        foreach ($names as $name) {
            if (! array_key_exists($name, $record)) {
                continue;
            }
            $rows = $record[$name];
            unset($record[$name]);
            if (! is_array($rows)) {
                continue;
            }
            $included[$name] = self::page($rows);
            if (! in_array($name, $includable, true)) {
                $includable[] = $name;
            }
        }
        if ($included === []) {
            return $record;
        }

        return ['etag' => '"r0fb753a5390af3bd726c2954dabfbcf0"', ...$record, 'included' => $included, 'includable' => $includable, 'includeWaiting' => is_array($record['includeWaiting'] ?? null) ? $record['includeWaiting'] : []];
    }

    /**
     * Rows as the one page of their list.
     *
     * @param  array<array-key, mixed>  $rows  The rows.
     * @return array{items: list<mixed>, nextCursor: null, previousCursor: null}
     */
    public static function page(array $rows): array
    {
        return ['items' => array_values($rows), 'nextCursor' => null, 'previousCursor' => null];
    }
}
