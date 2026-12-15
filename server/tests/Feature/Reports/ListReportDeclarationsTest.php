<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Contracts\Reports\ListReport;
use App\Contracts\Reports\SortedReport;
use App\Enums\Catalogue\Permission;
use App\Services\Reports\ReportDefinitions;
use PHPUnit\Framework\Attributes\Group;

/**
 * Each list's report declares what its list's filters and orders ask (docs/design.md REP-3, API-5,
 * SEC-10): every parameter that is a filter of its list, and every order, asks for everyone at least
 * the permission the list's own query field says shows its field in the committed contract
 * (`x-shownWith`, any one of several enough), so a run, a saved view and a schedule are refused what the
 * list refuses. Every report of a list is held to it, by the list it stands for.
 *
 * It holds a rule over the whole contract or the whole code, so it is in the group rules, which `mh test rules`
 * runs before every change is landed.
 */
#[Group('rules')]
final class ListReportDeclarationsTest extends ReportsTestCase
{
    /** The list operation each list's report stands for, by the report's key. */
    private const array LISTS = [
        'peopleList' => 'listPeople',
        'membershipList' => 'listMemberships',
        'invoiceList' => 'listInvoices',
        'paymentList' => 'listPayments',
        'toolList' => 'listTools',
        'integrationKeyList' => 'listIntegrationKeys',
        'recurringItemList' => 'listRecurringItems',
        'certificationHoldingList' => 'listCertificationHoldings',
        'accessRecordList' => 'listAccessRecords',
        'managedSessionList' => 'listSessions',
        'certificationList' => 'listCertifications',
        'programList' => 'listPrograms',
    ];

    public function test_each_list_reports_parameters_and_orders_ask_what_its_lists_filters_and_orders_ask(): void
    {
        $contract = json_decode((string) file_get_contents(base_path('../api/openapi.json')), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($contract);
        $fields = [];
        foreach ($contract['paths'] as $operations) {
            $operation = $operations['get'] ?? null;
            if (is_array($operation) && in_array($operation['operationId'] ?? null, self::LISTS, true)) {
                foreach ($operation['parameters'] ?? [] as $parameter) {
                    if (is_array($parameter) && isset($parameter['name'])) {
                        $fields[$operation['operationId']][$parameter['name']] = $parameter['x-shownWith'] ?? null;
                    }
                }
            }
        }
        $checked = 0;
        $reports = [];
        foreach ($this->app->make(ReportDefinitions::class)->all() as $key => $definition) {
            if (! $definition instanceof ListReport) {
                continue;
            }
            $reports[] = $key;
            $this->assertArrayHasKey($key, self::LISTS, "{$key} names the list it stands for here.");
            $list = $fields[self::LISTS[$key]] ?? [];
            $this->assertNotSame([], $list, "The contract holds the list {$key} stands for.");
            foreach ($definition->parameters() as $parameter) {
                $this->assertArrayHasKey($parameter->name, $list, "{$key} {$parameter->name} is a filter of its list.");
                $this->assertAsks(self::keys($list[$parameter->name]), $parameter->permissions(), "{$key} {$parameter->name}");
                $checked++;
            }
            foreach ($definition instanceof SortedReport ? $definition->sorts() : [] as $sort) {
                $this->assertAsks(self::keys(is_array($list['sort'] ?? null) ? $list['sort'][$sort->value] ?? null : null), $sort->permissions(), "{$key} sort {$sort->value}");
                $checked++;
            }
        }
        sort($reports);
        $this->assertSame(['accessRecordList', 'certificationHoldingList', 'certificationList', 'integrationKeyList', 'invoiceList', 'managedSessionList', 'membershipList', 'paymentList', 'peopleList', 'programList', 'recurringItemList', 'toolList'], $reports);
        $this->assertGreaterThan(15, $checked);
    }

    /**
     * Assert that what a report asks takes in what its list's field says shows it.
     *
     * @param  list<string>  $shownWith  The keys of the list field's `x-shownWith`, any one of which is enough; none for none.
     * @param  list<Permission>  $asked  What the report asks, every one needed.
     * @param  string  $what  The report's parameter or order.
     */
    private function assertAsks(array $shownWith, array $asked, string $what): void
    {
        if ($shownWith === []) {
            return;
        }
        $keys = array_map(static fn (Permission $permission): string => $permission->value, $asked);
        $this->assertNotSame([], array_intersect($shownWith, $keys), "{$what} asks ".implode(' or ', $shownWith).', as its list does.');
    }

    /**
     * The keys an `x-shownWith` holds.
     *
     * @param  array<mixed>|null  $shownWith  As the contract writes it: a list of keys, or nothing.
     * @return list<string>
     */
    private static function keys(?array $shownWith): array
    {
        return $shownWith === null ? [] : array_values(array_map(strval(...), array_filter($shownWith, is_string(...))));
    }
}
