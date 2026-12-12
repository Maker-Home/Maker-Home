<?php

declare(strict_types=1);

namespace Tests\Feature\Metrics;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Services\Ledger\LedgerReader;
use App\Services\Reports\Money\PaymentsCollectedMetric;

/**
 * The metric of the money collected through listMetrics (docs/design.md REP-1, QUE-1, API-18, P12): it is
 * given only to a caller who holds `money.payment.view`, which no limit narrows, beside `reports.metric.view`, to
 * an integration key given both, and to a personal token only where its person left it the money area.
 */
final class PaymentsCollectedListTest extends MetricsTestCase
{
    private const string QUERY = '&key='.PaymentsCollectedMetric::KEY;

    public function test_it_is_given_with_the_permission_of_the_payments_list_and_left_out_without_it(): void
    {
        [, $both] = $this->signedIn([Permission::ReportsMetricView, Permission::MoneyChargeView, Permission::MoneyPaymentView, Permission::MoneyRefundOrderView]);
        [, $metricsOnly] = $this->signedIn([Permission::ReportsMetricView]);

        $given = $this->metricsOf($both, self::QUERY)[PaymentsCollectedMetric::KEY] ?? null;
        $this->assertIsArray($given);
        $this->assertSame(['Payments collected', 'money', $this->app->make(LedgerReader::class)->currency(), null, now()->startOfMonth()->format('Y-m-d'), now()->endOfMonth()->format('Y-m-d')], [$given['name'], $given['unit'], $given['currency'], $given['total'], $given['from'], $given['until']]);
        $this->assertSame([], $this->metricsOf($metricsOnly, self::QUERY), 'Left out without the permission.');
    }

    public function test_an_integration_key_given_both_permissions_is_answered(): void
    {
        $key = $this->key([Permission::ReportsMetricView, Permission::MoneyChargeView, Permission::MoneyPaymentView, Permission::MoneyRefundOrderView]);

        $this->assertSame([PaymentsCollectedMetric::KEY], array_keys($this->metricsOf($key, self::QUERY)));
    }

    public function test_a_personal_token_is_its_person_and_one_narrowed_away_from_money_is_not_given_it(): void
    {
        $person = $this->people->withSignIn();
        $this->callers->signedIn($person);
        $this->grantPermissionsTo($person, [Permission::ReportsMetricView, Permission::MoneyChargeView, Permission::MoneyPaymentView, Permission::MoneyRefundOrderView]);

        $whole = $this->callers->withPersonalToken($person)['headers'];
        $withMoney = $this->callers->withPersonalToken($person, [TokenScope::ReportsRead, TokenScope::MoneyRead, TokenScope::RolePowers])['headers'];
        $withoutMoney = $this->callers->withPersonalToken($person, [TokenScope::ReportsRead, TokenScope::RolePowers])['headers'];

        $this->assertArrayHasKey(PaymentsCollectedMetric::KEY, $this->metricsOf($whole, self::QUERY));
        $this->assertArrayHasKey(PaymentsCollectedMetric::KEY, $this->metricsOf($withMoney, self::QUERY));
        $this->assertSame([], $this->metricsOf($withoutMoney, self::QUERY), 'Narrowed away from money, it is left out.');
    }
}
