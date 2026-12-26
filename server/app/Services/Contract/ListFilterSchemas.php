<?php

declare(strict_types=1);

namespace App\Services\Contract;

use App\Enums\Catalogue\Permission;
use App\Http\Resources\Lists\ListNeighbors;
use App\Support\Api\Visibility;
use App\Support\Contract\ContractError;
use App\Support\Contract\ContractFrame;
use App\Support\Contract\DayRange;
use App\Support\Contract\Filter;
use App\Support\Contract\SchemaRegistry;
use App\Support\Contract\ShownWith;

/**
 * What a list's filters and orders ask of a caller, written into the contract (API-5, SEC-10): on each
 * query field of a list, and of a neighbors read, that filters on a field shown with a permission,
 * `x-shownWith`, the keys of the permissions that show that field for every record, any one of them
 * enough; and on `sort`, `x-shownWith` as a map of each of its values that orders by such a field to the
 * same list.
 *
 * A list is an operation whose answer holds `items`, a list of one resource class, as a page does with
 * its `nextCursor` and a list of what is due over some days does without one; a neighbors read is one
 * that answers {@see ListNeighbors}, at `<list>/{id}/neighbors` beside its list, and its filters read its
 * list's row. What a filter reads is its form request's {@see Filter}; what a value of `sort` orders by
 * is the field it names, a leading minus aside. The permission of a field is its {@see ShownWith}, or on
 * a person's record the permission its {@see Visibility} class is seen with for every person; a field
 * with neither asks none. A permission is written only where a caller who may call the list need not
 * hold it: none is written where the list's own permission is among those that show the field. It stops
 * at a filter that names a field the request does not take or names one twice, at one that both reads a
 * field and says a permission of its own, at a field or an order that a row does not carry, at a field
 * shown both by a visibility class and by a permission, at a request that declares filters and answers
 * no list, at a neighbors read with no list beside it or with other filters than its list's, the place
 * its record's link carried ({@see PLACE}) aside, at a range of days ({@see DayRange}) that names a field
 * the request does not take, at one whose preset has no filter reading what its bounds read, at a
 * request with two ranges, and at a bound of a range misnamed: a moment's is the moment it reads without its
 * `At`, then `From` or `Before`, and a day's is `from` or `until`.
 */
final readonly class ListFilterSchemas
{
    /** The query field that says the order of a list. */
    public const string SORT = 'sort';

    /** The query field of a neighbors read that carries the record's place in its list where the list keeps no order of its own to place it by, as a search does. */
    public const string PLACE = 'at';

    /**
     * The operations with what each list's filters and orders ask written in, and the problems found.
     *
     * @param  list<array{method: string, path: string, tag: string, operationId: string, operation: array<string, mixed>, pathParameters: array<string, array<string, mixed>>}>  $described  The operations.
     * @param  array<string, ?class-string>  $requests  The form request of each operation, by its id.
     * @param  SchemaRegistry  $registry  The named schemas the operations were written with.
     * @return array{0: list<array{method: string, path: string, tag: string, operationId: string, operation: array<string, mixed>, pathParameters: array<string, array<string, mixed>>}>, 1: list<string>}
     */
    public function written(array $described, array $requests, SchemaRegistry $registry): array
    {
        $problems = [];
        $rows = [];
        foreach ($described as $operation) {
            if ($operation['method'] === 'get') {
                $rows[$operation['path']] = $this->rowOf($operation['operation'], $registry);
            }
        }
        foreach ($described as $index => $operation) {
            $request = $requests[$operation['operationId']] ?? null;
            $filters = $request === null ? [] : (new \ReflectionClass($request))->getAttributes(Filter::class);
            $row = $operation['method'] === 'get' ? $rows[$operation['path']] ?? null : null;
            $neighbors = $operation['method'] === 'get' && $this->getResourceOrigin($operation['operation'], $registry) === ListNeighbors::class;
            if ($neighbors) {
                $list = (string) preg_replace('#/\{[^}]+\}/neighbors$#', '', $operation['path']);
                $row = $list !== $operation['path'] ? $rows[$list] ?? null : null;
                if ($row === null) {
                    $problems[] = "{$operation['operationId']}: it answers a record's neighbors, and no list stands at {$list} beside it";

                    continue;
                }
                $problems = [...$problems, ...$this->sameFilters($operation, $described, $list)];
            }
            if ($row === null) {
                if ($filters !== []) {
                    $problems[] = "{$operation['operationId']}: its request declares filters, and it answers no list";
                }

                continue;
            }
            try {
                $described[$index]['operation']['parameters'] = $this->parameters($operation['operation'], $filters, $row, $registry, $request);
            } catch (ContractError $error) {
                $problems = [...$problems, ...array_map(static fn (string $problem): string => "{$operation['operationId']}: {$problem}", $error->problems)];
            }
        }

        return [$described, $problems];
    }

    /**
     * The resource class of one row of the list an operation answers; null where it answers no list.
     *
     * @param  array<string, mixed>  $operation  The operation as written.
     * @param  SchemaRegistry  $registry  The named schemas.
     * @return ?class-string
     */
    private function rowOf(array $operation, SchemaRegistry $registry): ?string
    {
        $name = self::getResourceName($operation);
        $schema = $name === null ? null : $registry->schema($name);
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $items = is_array($properties['items'] ?? null) ? $properties['items'] : [];
        if (($items['type'] ?? null) !== 'array' || ! is_array($items['items'] ?? null)) {
            return null;
        }
        $reference = $items['items']['$ref'] ?? null;
        $origin = is_string($reference) ? $registry->origin(substr($reference, strlen('#/components/schemas/'))) : null;

        return $origin !== null && class_exists($origin) ? $origin : null;
    }

    /**
     * What defined the named schema an operation answers with, where it answers one.
     *
     * @param  array<string, mixed>  $operation  The operation as written.
     * @param  SchemaRegistry  $registry  The named schemas.
     */
    private function getResourceOrigin(array $operation, SchemaRegistry $registry): ?string
    {
        $name = self::getResourceName($operation);

        return $name === null ? null : $registry->origin($name);
    }

    /**
     * The name of the schema an operation's success answers with, where it is a named one.
     *
     * @param  array<string, mixed>  $operation  The operation as written.
     */
    private static function getResourceName(array $operation): ?string
    {
        $responses = is_array($operation['responses'] ?? null) ? $operation['responses'] : [];
        $answer = is_array($responses['200'] ?? null) ? $responses['200'] : [];
        $content = is_array($answer['content'] ?? null) ? $answer['content'] : [];
        $json = is_array($content['application/json'] ?? null) ? $content['application/json'] : [];
        $schema = is_array($json['schema'] ?? null) ? $json['schema'] : [];
        $reference = $schema['$ref'] ?? null;

        return is_string($reference) ? substr($reference, strlen('#/components/schemas/')) : null;
    }

    /**
     * Where a neighbors read takes other filters than its list: the two take the same query fields, the
     * page and the place a record's link carried aside.
     *
     * @param  array{method: string, path: string, tag: string, operationId: string, operation: array<string, mixed>, pathParameters: array<string, array<string, mixed>>}  $neighbors  The neighbors read.
     * @param  list<array{method: string, path: string, tag: string, operationId: string, operation: array<string, mixed>, pathParameters: array<string, array<string, mixed>>}>  $described  The operations.
     * @param  string  $list  The list's path.
     * @return list<string>
     */
    private function sameFilters(array $neighbors, array $described, string $list): array
    {
        foreach ($described as $operation) {
            if ($operation['method'] === 'get' && $operation['path'] === $list) {
                $theirs = self::queryNames($operation['operation']);
                $own = array_values(array_diff(self::queryNames($neighbors['operation']), [self::PLACE]));
                if ($theirs !== $own) {
                    return ["{$neighbors['operationId']}: it takes the filters ".implode(', ', $own).", and its list {$operation['operationId']} takes ".implode(', ', $theirs)];
                }
            }
        }

        return [];
    }

    /**
     * The names of an operation's own query fields, the page's aside, in their order.
     *
     * @param  array<string, mixed>  $operation  The operation as written.
     * @return list<string>
     */
    private static function queryNames(array $operation): array
    {
        $names = [];
        foreach (is_array($operation['parameters'] ?? null) ? $operation['parameters'] : [] as $parameter) {
            if (is_array($parameter) && ($parameter['in'] ?? null) === 'query' && is_string($parameter['name'] ?? null)
                && ! in_array($parameter['name'], ContractFrame::PAGE_PARAMETERS, true)) {
                $names[] = $parameter['name'];
            }
        }

        return $names;
    }

    /**
     * A list's parameters with what each filter and order asks written on it.
     *
     * @param  array<string, mixed>  $operation  The operation as written.
     * @param  list<\ReflectionAttribute<Filter>>  $filters  The filters its request declares.
     * @param  class-string  $row  The resource class of one row.
     * @param  SchemaRegistry  $registry  The named schemas.
     * @param  ?class-string  $request  The form request, for its range of days; null for none.
     * @return list<mixed>
     *
     * @throws ContractError For what the filters declare wrong.
     */
    private function parameters(array $operation, array $filters, string $row, SchemaRegistry $registry, ?string $request): array
    {
        /** @var list<mixed> $parameters */
        $parameters = is_array($operation['parameters'] ?? null) ? $operation['parameters'] : [];
        $listPermission = is_string($operation['x-permission'] ?? null) ? $operation['x-permission'] : null;
        $taken = array_flip(self::queryNames($operation));
        $problems = [];
        $declared = [];
        foreach ($filters as $attribute) {
            $filter = $attribute->newInstance();
            if (! isset($taken[$filter->field]) || $filter->field === self::SORT) {
                $problems[] = "the filter {$filter->field} is not a filter its request takes";

                continue;
            }
            if (isset($declared[$filter->field])) {
                $problems[] = "the filter {$filter->field} is declared twice";

                continue;
            }
            if ($filter->reads !== null && $filter->shownWith !== null) {
                $problems[] = "the filter {$filter->field} both reads a field and says a permission of its own";

                continue;
            }
            $declared[$filter->field] = $filter;
        }
        if ($request !== null) {
            $problems = [...$problems, ...self::rangeProblems($request, $taken, $declared)];
        }
        foreach ($parameters as $index => $parameter) {
            if (! is_array($parameter) || ($parameter['in'] ?? null) !== 'query' || ! is_string($parameter['name'] ?? null)) {
                continue;
            }
            $name = $parameter['name'];
            $misnamed = self::rangeNameProblem($name, $parameter, $declared[$name] ?? null);
            if ($misnamed !== null) {
                $problems[] = $misnamed;
            }
            try {
                if ($name === self::SORT) {
                    $shownWith = $this->orders($parameter, $row, $listPermission, $registry);
                } elseif (isset($declared[$name])) {
                    $filter = $declared[$name];
                    $permissions = $filter->shownWith !== null ? $filter->shownWith->permissions : $this->fieldPermissions($row, $filter->reads ?? $name);
                    $shownWith = self::shownWith($permissions, $listPermission);
                } else {
                    continue;
                }
            } catch (ContractError $error) {
                $problems = [...$problems, ...$error->problems];

                continue;
            }
            if ($shownWith !== null) {
                $parameters[$index]['x-shownWith'] = $shownWith;
            }
        }
        if ($problems !== []) {
            throw new ContractError($problems);
        }

        return $parameters;
    }

    /**
     * What is wrong with a request's range of days: one range at most, each of its fields one the request
     * takes, and its preset filtered on what its first bound reads, so the two ask the same permission.
     *
     * @param  class-string  $request  The form request.
     * @param  array<string, int>  $taken  The query fields it takes, by name.
     * @param  array<string, Filter>  $declared  Its filters, by field.
     * @return list<string>
     */
    private static function rangeProblems(string $request, array $taken, array $declared): array
    {
        $ranges = (new \ReflectionClass($request))->getAttributes(DayRange::class);
        if (count($ranges) > 1) {
            return ['its request declares more than one range of days'];
        }
        if ($ranges === []) {
            return [];
        }
        $range = $ranges[0]->newInstance();
        $problems = [];
        foreach ([$range->from, $range->to, $range->preset] as $field) {
            if (! isset($taken[$field])) {
                $problems[] = "its range of days names {$field}, which is not a field its request takes";
            }
        }
        $preset = $declared[$range->preset] ?? null;
        $bound = $declared[$range->from] ?? null;
        if ($preset === null || $bound === null || ($preset->reads ?? $preset->field) !== ($bound->reads ?? $bound->field) || ($preset->shownWith === null ? [] : $preset->shownWith->permissions) !== ($bound->shownWith === null ? [] : $bound->shownWith->permissions)) {
            $problems[] = "the preset {$range->preset} has no filter that reads what its bounds read";
        }

        return $problems;
    }

    /**
     * What is wrong with the name of a query field that bounds a range (API-5): a moment's is the moment it reads
     * without its `At`, then `From` or `Before`, the moment `at` giving `from` and `before`; a day's is `from` or
     * `until`. Null where it is named so, or bounds no range.
     *
     * @param  string  $name  The query field.
     * @param  array<mixed>  $parameter  The query field as written.
     * @param  ?Filter  $filter  Its filter, which says the field it reads; null where it declares none.
     */
    private static function rangeNameProblem(string $name, array $parameter, ?Filter $filter): ?string
    {
        $schema = is_array($parameter['schema'] ?? null) ? $parameter['schema'] : [];
        $format = $schema['format'] ?? null;
        if ($format === 'date') {
            return in_array($name, ['from', 'until'], true) ? null : "the filter {$name} bounds a range of days, and is not named from or until";
        }
        if ($format !== 'date-time') {
            return null;
        }
        $reads = $filter?->reads;
        if ($reads === null) {
            return "the filter {$name} bounds a range of moments, and its filter does not say the moment it reads";
        }
        $stem = $reads === 'at' ? '' : (string) preg_replace('/At$/', '', $reads);
        $named = $stem === '' ? ['from', 'before'] : [$stem.'From', $stem.'Before'];

        return in_array($name, $named, true) ? null : "the filter {$name} bounds a range of moments of {$reads}, and is not named ".implode(' or ', $named);
    }

    /**
     * What `sort` asks: each value that orders by a field shown with a permission, to that permission;
     * null where none does.
     *
     * @param  array<mixed>  $parameter  The `sort` query field.
     * @param  class-string  $row  The resource class of one row.
     * @param  ?string  $listPermission  The list's own permission.
     * @param  SchemaRegistry  $registry  The named schemas.
     * @return ?array<string, list<string>>
     *
     * @throws ContractError For a value that orders by what a row does not carry.
     */
    private function orders(array $parameter, string $row, ?string $listPermission, SchemaRegistry $registry): ?array
    {
        $schema = is_array($parameter['schema'] ?? null) ? $parameter['schema'] : [];
        $reference = $schema['$ref'] ?? null;
        if (is_string($reference)) {
            $schema = $registry->schema(substr($reference, strlen('#/components/schemas/'))) ?? [];
        }
        $values = is_array($schema['enum'] ?? null) ? $schema['enum'] : null;
        if ($values === null) {
            throw new ContractError(['its sort is not a list of values, each a field it orders by']);
        }
        $asked = [];
        $problems = [];
        foreach ($values as $value) {
            $value = (string) $value;
            try {
                $shownWith = self::shownWith($this->fieldPermissions($row, ltrim($value, '-')), $listPermission);
            } catch (ContractError $error) {
                $problems = [...$problems, ...array_map(static fn (string $problem): string => "its order {$value}: {$problem}", $error->problems)];

                continue;
            }
            if ($shownWith !== null) {
                $asked[$value] = $shownWith;
            }
        }
        if ($problems !== []) {
            throw new ContractError($problems);
        }

        return $asked === [] ? null : $asked;
    }

    /**
     * The permissions that show a field of a row for every record, any one of them enough; none where
     * every caller who is given the row sees it.
     *
     * @param  class-string  $row  The resource class of one row.
     * @return list<Permission>
     *
     * @throws ContractError For a field the row does not carry, or one shown both by its class and by a permission.
     */
    private function fieldPermissions(string $row, string $field): array
    {
        $class = new \ReflectionClass($row);
        if (! $class->hasProperty($field) || ! $class->getProperty($field)->isPublic() || $class->getProperty($field)->isStatic()) {
            throw new ContractError(["{$field} is not a field of {$row}"]);
        }
        $property = $class->getProperty($field);
        $shownWith = $property->getAttributes(ShownWith::class);
        $visibility = $property->getAttributes(Visibility::class);
        if ($shownWith !== [] && $visibility !== []) {
            throw new ContractError(["{$field} of {$row} is shown both by its visibility class and by a permission, which no one key names"]);
        }
        if ($shownWith !== []) {
            return $shownWith[0]->newInstance()->permissions;
        }
        if ($visibility !== []) {
            return [$visibility[0]->newInstance()->class->getVisibilityPermission()];
        }

        return [];
    }

    /**
     * The `x-shownWith` of some permissions: the list of their keys for every record, and null where there
     * is none, or where the list's own permission is one of them. A key only a relationship gives, for one's
     * own record, is left out: a filter or an order runs across every row of the list, which no relationship
     * to one record reaches.
     *
     * @param  list<Permission>  $permissions  The permissions, any one of them enough.
     * @param  ?string  $listPermission  The list's own permission.
     * @return ?list<string>
     */
    private static function shownWith(array $permissions, ?string $listPermission): ?array
    {
        $keys = array_values(array_map(static fn (Permission $permission): string => $permission->value, array_filter($permissions, static fn (Permission $permission): bool => ! $permission->isMine())));
        if ($keys === [] || in_array($listPermission, $keys, true)) {
            return null;
        }

        return $keys;
    }
}
