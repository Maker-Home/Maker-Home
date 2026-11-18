<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin\Lists;

use App\ApiClient\PermissionKey;
use App\Enums\ListFilterType;
use App\Http\Controllers\Admin\People\PeopleList;
use App\Support\Admin\Lists\BuiltInView;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListOrder;
use App\Support\Admin\Lists\NeighborsRead;
use PHPUnit\Framework\TestCase;

/**
 * The list of people's declaration agrees with the contract (docs/design.md ADM-1, API-5): each filter is
 * a query field of listPeople and of readPersonNeighbors, a choice offers the values its enum holds, each
 * order is a value of `sort`, and each names the permissions the contract says show its field
 * (`x-shownWith`), so the bar leaves out exactly what the API would refuse.
 */
final class PeopleListDeclarationTest extends TestCase
{
    public function test_each_filter_and_order_is_the_operations_own_with_the_permissions_that_show_its_field(): void
    {
        $list = PeopleList::declaration();
        $this->assertTrue(is_a((string) $list->neighbors, NeighborsRead::class, true));
        foreach (['/api/v1/people' => 'listPeople', '/api/v1/people/{personId}/neighbors' => 'readPersonNeighbors'] as $path => $operation) {
            $parameters = self::parameters($path, $operation);
            foreach ([$list->search, ...$list->filters] as $filter) {
                $this->assertNotNull($filter);
                $declared = $parameters[$filter->field] ?? null;
                $this->assertIsArray($declared, $operation.' takes '.$filter->field.'.');
                $this->assertSame(self::shownWith($declared['x-shownWith'] ?? []), array_map(static fn (PermissionKey $key): string => $key->value, $filter->shownWith), $filter->field.' names the permissions that show it.');
                if ($filter->type === ListFilterType::Choice) {
                    $this->assertSame(self::enum($declared), array_keys($filter->choices), $filter->field.' offers every value of its enum.');
                }
            }
            $sort = $parameters[ListDeclaration::SORT];
            $this->assertSame(self::enum($sort), array_map(static fn (ListOrder $order): string => $order->value, $list->orders));
            foreach ($list->orders as $order) {
                $this->assertSame(self::shownWith($sort['x-shownWith'][$order->value] ?? []), array_map(static fn (PermissionKey $key): string => $key->value, $order->shownWith));
            }
        }
        $this->assertSame(['Good standing', 'In grace', 'Lapsed', 'Suspended', 'No sign-in'], array_map(static fn (BuiltInView $view): string => $view->name, $list->views));
    }

    /**
     * An operation's query parameters, by name.
     *
     * @param  string  $path  The operation's path.
     * @param  string  $operation  Its id, to check the path names it.
     * @return array<string, array<string, mixed>>
     */
    private static function parameters(string $path, string $operation): array
    {
        $contract = self::contract();
        $read = $contract['paths'][$path]['get'] ?? null;
        self::assertIsArray($read);
        self::assertSame($operation, $read['operationId']);
        $parameters = [];
        foreach ($read['parameters'] as $parameter) {
            if (($parameter['in'] ?? '') === 'query') {
                $parameters[(string) $parameter['name']] = $parameter;
            }
        }

        return $parameters;
    }

    /**
     * The committed contract.
     *
     * @return array<string, mixed>
     */
    private static function contract(): array
    {
        $contract = json_decode((string) file_get_contents(dirname(__DIR__, 6).'/api/openapi.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($contract);

        return $contract;
    }

    /**
     * The permissions `x-shownWith` names, as a list.
     *
     * @param  string|list<string>  $shownWith  What the contract holds: a key, a list of keys, or an empty list for none.
     * @return list<string>
     */
    private static function shownWith(string|array $shownWith): array
    {
        return is_string($shownWith) ? [$shownWith] : $shownWith;
    }

    /**
     * The values of a parameter's enum, from the contract's schema it names.
     *
     * @param  array<string, mixed>  $parameter  The parameter.
     * @return list<string>
     */
    private static function enum(array $parameter): array
    {
        $contract = self::contract();
        $schema = $parameter['schema'] ?? [];
        self::assertIsArray($schema);
        $ref = $schema['$ref'] ?? null;
        if (is_string($ref)) {
            $schema = $contract['components']['schemas'][basename($ref)];
        }

        return array_values(array_map('strval', $schema['enum'] ?? []));
    }
}
