<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin\Lists;

use App\ApiClient\PermissionKey;
use App\Enums\ListFilterType;
use App\Http\Controllers\Admin\BillingSwitch\ShadowChargeList;
use App\Http\Controllers\Admin\Money\Billing\BillingRunList;
use App\Http\Controllers\Admin\Money\Billing\UpcomingRenewalList;
use App\Http\Controllers\Admin\Money\DiscountCodes\DiscountCodeClaimList;
use App\Http\Controllers\Admin\Money\Disputes\DisputeList;
use App\Http\Controllers\Admin\Money\Invoices\InvoiceList;
use App\Http\Controllers\Admin\Money\Payments\PaymentList;
use App\Http\Controllers\Admin\Money\Recovery\RecoveryCaseList;
use App\Support\Admin\Lists\BuiltInView;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\NeighborsRead;
use App\Support\Api\OperationPermission;
use PHPUnit\Framework\TestCase;

/**
 * The declarations of the lists of invoices and of payments agree with the contract (docs/design.md
 * ADM-1, API-5): each filter is a query field of the list's operation, and of the read of neighbors where
 * the list has one, a choice offers the values its enum holds, a range of days taken as moments is of
 * moments in the contract, and each names the permissions the contract says show its field
 * (`x-shownWith`). Neither has a search or an order, since neither operation takes one; the payer is set
 * elsewhere; and the invoices' built-in views are Unpaid, Partially paid and Overdue. Shadow billing, the
 * upcoming renewals, the billing runs and a discount code's claims agree with their operations too, each choice
 * a value its field's pattern takes where the field is a list of values; the payments board and the disputes
 * step, and agree with their lists and their reads of neighbors.
 */
final class MoneyListDeclarationsTest extends TestCase
{
    public function test_the_invoices_filters_are_the_operations_own_with_the_permissions_that_show_them(): void
    {
        $list = InvoiceList::declaration();

        $this->assertSame(['listInvoices', InvoiceList::class, 'invoiceList'], [$list->operation, $list->neighbors, $list->report]);
        $this->assertTrue(is_a((string) $list->neighbors, NeighborsRead::class, true));
        $this->assertNull($list->search);
        $this->assertSame([], $list->orders);
        foreach (['/api/v1/invoices' => 'listInvoices', '/api/v1/invoices/{invoiceId}/neighbors' => 'readInvoiceNeighbors'] as $path => $operation) {
            self::assertAgrees($list, self::parameters($path, $operation), $operation);
        }
        $this->assertSame(['state', 'type', 'overdue', 'raisedFrom'], array_map(static fn (ListFilter $filter): string => $filter->field, array_values(array_filter($list->filters, static fn (ListFilter $filter): bool => $filter->shown))));
        $this->assertSame(['personId'], array_map(static fn (ListFilter $filter): string => $filter->field, array_values(array_filter($list->filters, static fn (ListFilter $filter): bool => $filter->elsewhere))));
        $this->assertSame([
            'Unpaid' => ['state' => 'open'], 'Partially paid' => ['state' => 'partPaid'], 'Overdue' => ['overdue' => 'yes'],
        ], array_combine(array_map(static fn (BuiltInView $view): string => $view->name, $list->views), array_map(static fn (BuiltInView $view): array => $view->query, $list->views)));
    }

    public function test_the_payments_one_filter_is_the_payer_set_elsewhere(): void
    {
        $list = PaymentList::declaration();

        $this->assertSame(['listPayments', PaymentList::class, 'paymentList'], [$list->operation, $list->neighbors, $list->report]);
        $this->assertNull($list->search);
        $this->assertSame([], $list->orders);
        $this->assertSame([], $list->views);
        self::assertAgrees($list, self::parameters('/api/v1/payments', 'listPayments'), 'listPayments');
        $this->assertSame(['personId'], $list->filterFields());
        $this->assertTrue($list->filters[0]->elsewhere);
    }

    public function test_the_payments_board_and_the_disputes_step_and_their_filters_are_their_reads_of_neighbors_own_too(): void
    {
        foreach ([
            [RecoveryCaseList::declaration(), RecoveryCaseList::class, '/api/v1/recoveryCases', 'listRecoveryCases', '/api/v1/recoveryCases/{recoveryCaseId}/neighbors', 'readRecoveryCaseNeighbors'],
            [DisputeList::declaration(), DisputeList::class, '/api/v1/disputes', 'listDisputes', '/api/v1/disputes/{disputeId}/neighbors', 'readDisputeNeighbors'],
        ] as [$list, $class, $path, $operation, $neighborsPath, $neighbors]) {
            $this->assertSame([$operation, $class, null, null, []], [$list->operation, $list->neighbors, $list->report, $list->search, $list->orders], $operation.' steps, and has no report, search or order.');
            self::assertAgrees($list, self::parameters($path, $operation), $operation);
            self::assertAgrees($list, self::parameters($neighborsPath, $neighbors), $neighbors);
            foreach ($list->filters as $filter) {
                $this->assertTrue($filter->shown, $operation.': '.$filter->label.' is shown from the start.');
            }
        }
    }

    public function test_shadow_billing_the_two_billing_lists_the_claims_and_the_payments_board_agree_with_their_operations(): void
    {
        $lists = [
            [ShadowChargeList::declaration(), '/api/v1/shadowCharges', 'listShadowCharges'],
            [UpcomingRenewalList::declaration(), '/api/v1/upcomingRenewals', 'listUpcomingRenewals'],
            [BillingRunList::declaration(), '/api/v1/billingRuns', 'listBillingRuns'],
            [DiscountCodeClaimList::declaration(), '/api/v1/discountCodes/{discountCodeId}/claims', 'listDiscountCodeClaims'],
        ];

        foreach ($lists as [$list, $path, $operation]) {
            $this->assertSame($operation, $list->operation);
            $this->assertSame([null, null, null, []], [$list->neighbors, $list->report, $list->search, $list->orders], $operation.' has no stepping, report, search or order.');
            self::assertAgrees($list, self::parameters($path, $operation), $operation);
            foreach ($list->filters as $filter) {
                $this->assertTrue($filter->shown || in_array($filter->field, $list->routeParameters, true), $operation.': '.$filter->label.' is shown from the start, or is the record its path names.');
            }
        }
    }

    /**
     * Assert that each filter of a list is a query field of the operation, but the record its route's
     * path names, with the permissions that show it, the values of its enum for a choice, moments for a range taken as moments, and the
     * contract's preset for a range's preset.
     *
     * @param  ListDeclaration  $list  The list.
     * @param  array<string, array<string, mixed>>  $parameters  The operation's query parameters, by name.
     * @param  string  $operation  The operation's id, for the messages.
     */
    private static function assertAgrees(ListDeclaration $list, array $parameters, string $operation): void
    {
        foreach ($list->filters as $filter) {
            if (in_array($filter->field, $list->routeParameters, true)) {
                continue;
            }
            foreach ($filter->fields() as $field) {
                $declared = $parameters[$field] ?? null;
                self::assertIsArray($declared, $operation.' takes '.$field.'.');
                self::assertSame($declared['x-shownWith'] ?? [], array_map(static fn (PermissionKey|string $shows): string => $shows instanceof PermissionKey ? $shows->value : OperationPermission::of($shows), $filter->shownWith), $field.' names the permissions that show it.');
                if ($filter->type === ListFilterType::Days && $field === $filter->preset) {
                    self::assertSame('#/components/schemas/datePreset', $declared['schema']['$ref'] ?? null, $field.' is the preset the contract names.');
                } elseif ($filter->type === ListFilterType::Days) {
                    self::assertSame($filter->moments ? 'date-time' : 'date', $declared['schema']['format'] ?? null, $field.' is taken as the contract says.');
                }
            }
            $pattern = $parameters[$filter->field]['schema']['pattern'] ?? null;
            if ($filter->type === ListFilterType::Choice && is_string($pattern)) {
                foreach (array_keys($filter->choices) as $choice) {
                    self::assertMatchesRegularExpression('/'.$pattern.'/', (string) $choice, $filter->field.' offers only what its field takes.');
                }
            } elseif ($filter->type === ListFilterType::Choice) {
                self::assertSame(self::enum($parameters[$filter->field]), array_keys($filter->choices), $filter->field.' offers every value of its enum.');
            }
        }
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
        $read = self::contract()['paths'][$path]['get'] ?? null;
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
     * The values of a parameter's enum, from the contract's schema it names.
     *
     * @param  array<string, mixed>  $parameter  The parameter.
     * @return list<string>
     */
    private static function enum(array $parameter): array
    {
        $schema = $parameter['schema'] ?? [];
        self::assertIsArray($schema);
        $ref = $schema['$ref'] ?? null;
        if (is_string($ref)) {
            $schema = self::contract()['components']['schemas'][basename($ref)];
        }

        return array_values(array_map('strval', $schema['enum'] ?? []));
    }
}
